from __future__ import annotations

import asyncio
import re
import io
from pathlib import Path
from typing import Any
import logging
import wave
import struct

from google import genai
from google.genai import types
from pydub import AudioSegment
from core.utils.config_loader import ProjectConfig

logger = logging.getLogger(__name__)

# ============ CONSTANTS ============
OUTPUT_SAMPLE_RATE = 22050
OUTPUT_CHANNELS = 1

# ============ HELPER FUNCTIONS ============

def _sanitize_text_for_tts(text: str) -> str:
    """Clean text for TTS engine."""
    # Удалить HTML/markdown
    text = re.sub(r'<[^>]+>', '', text)
    text = re.sub(r'\*\*(.*?)\*\*', r'\1', text)
    text = re.sub(r'\*(.*?)\*', r'\1', text)
    
    # Удалить множественные пробелы
    text = re.sub(r'\s+', ' ', text).strip()
    
    # Заменить сокращения
    replacements = {
        'ПН': 'понедельник',
        'ВТ': 'вторник',
        'СР': 'среда',
        'ЧТ': 'четверг',
        'ПТ': 'пятница',
        'СБ': 'суббота',
        'ВС': 'воскресенье',
    }
    for abbr, full in replacements.items():
        text = text.replace(abbr, full)
    
    return text


def _convert_mp3_to_wav(mp3_data: bytes, output_path: Path) -> float:
    """
    Convert MP3 from Gemini TTS to WAV format.
    Returns duration in seconds.
    """
    output_path.parent.mkdir(parents=True, exist_ok=True)
    
    try:
        # Load MP3 from bytes
        audio = AudioSegment.from_mp3(io.BytesIO(mp3_data))
        
        # Resample to 22050 Hz, mono
        audio = audio.set_frame_rate(OUTPUT_SAMPLE_RATE).set_channels(OUTPUT_CHANNELS)
        
        # Export as WAV
        audio.export(str(output_path), format="wav")
        
        duration = len(audio) / 1000.0  # Convert milliseconds to seconds
        logger.info(f"✅ Audio converted to WAV: {output_path} ({duration:.1f}s)")
        return duration
    except Exception as e:
        logger.error(f"❌ Audio conversion failed: {e}")
        raise


def _create_silent_wav(output_path: Path, duration_sec: float) -> float:
    """
    Create a silent WAV file as fallback.
    Returns duration in seconds.
    """
    output_path.parent.mkdir(parents=True, exist_ok=True)
    
    try:
        sample_rate = OUTPUT_SAMPLE_RATE
        num_samples = int(sample_rate * duration_sec)
        
        with wave.open(str(output_path), 'w') as wav_file:
            wav_file.setnchannels(OUTPUT_CHANNELS)
            wav_file.setsampwidth(2)
            wav_file.setframerate(sample_rate)
            # Write silent frames (16-bit signed PCM zeros)
            wav_file.writeframes(b'\x00' * (num_samples * 2))
        
        logger.warning(f"⚠️ Created silent WAV file: {output_path} ({duration_sec:.1f}s)")
        return duration_sec
    except Exception as e:
        logger.error(f"❌ Silent WAV creation failed: {e}")
        raise


async def _synthesize_gemini_tts_async(
    api_key: str,
    text: str,
    output_path: Path,
    speed: float = 1.0
) -> float:
    """
    Synthesize real speech with Gemini 2.5 Flash TTS.
    The API returns 24 kHz, mono, 16-bit PCM for this model.
    A silent placeholder is never treated as a successful TTS result.
    """
    if not text.strip():
        raise ValueError("TTS text is empty")

    output_path.parent.mkdir(parents=True, exist_ok=True)
    client = genai.Client(api_key=api_key)
    max_retries = 3
    last_error: Exception | None = None

    for attempt in range(max_retries):
        try:
            response = client.models.generate_content(
                model="gemini-2.5-flash-tts",
                contents=text,
                config=types.GenerateContentConfig(
                    response_modalities=["AUDIO"],
                    speech_config=types.SpeechConfig(
                        language_code="ru-RU",
                        voice_config=types.VoiceConfig(
                            prebuilt_voice_config=types.PrebuiltVoiceConfig(
                                voice_name="Kore"
                            )
                        ),
                    ),
                ),
            )

            candidates = getattr(response, "candidates", None) or []
            if not candidates or not getattr(candidates[0], "content", None):
                raise RuntimeError("Gemini TTS returned no candidates")
            parts = getattr(candidates[0].content, "parts", None) or []
            audio_data = None
            for part in parts:
                inline_data = getattr(part, "inline_data", None)
                if inline_data and getattr(inline_data, "data", None):
                    audio_data = inline_data.data
                    break
            if not audio_data:
                raise RuntimeError("Gemini TTS response contains no audio data")

            # Some SDK/model combinations may return a complete WAV file;
            # Gemini 2.5 Flash TTS normally returns headerless PCM.
            if audio_data[:4] == b"RIFF":
                output_path.write_bytes(audio_data)
            else:
                with wave.open(str(output_path), "wb") as wav_file:
                    wav_file.setnchannels(OUTPUT_CHANNELS)
                    wav_file.setsampwidth(2)
                    wav_file.setframerate(24000)
                    wav_file.writeframes(audio_data)

            with wave.open(str(output_path), "rb") as wav_file:
                frames = wav_file.readframes(wav_file.getnframes())
                if not frames or not any(frames):
                    raise RuntimeError("Gemini TTS returned silent audio")
                duration = wav_file.getnframes() / float(wav_file.getframerate())

            logger.info("Gemini TTS generated real speech: %s (%.1fs)", output_path, duration)
            return duration

        except Exception as exc:
            last_error = exc
            message = str(exc).lower()
            is_quota = "429" in message or "quota" in message or "resource_exhausted" in message
            if is_quota and attempt < max_retries - 1:
                wait_time = (attempt + 1) * 20
                logger.warning("Gemini TTS quota limit; retrying in %ss", wait_time)
                await asyncio.sleep(wait_time)
                continue
            logger.exception("Gemini TTS attempt %s/%s failed", attempt + 1, max_retries)
            if attempt < max_retries - 1 and not is_quota:
                await asyncio.sleep(2 * (attempt + 1))

    raise RuntimeError(f"Gemini TTS failed; no silent audio was substituted: {last_error}") from last_error


async def _synthesize_shorts_async(
    config: ProjectConfig,
    script: dict[str, Any],
    api_key: str
) -> tuple[str, float]:
    """
    Synthesize shorts script using Gemini TTS.
    Returns (path, duration_sec)
    """
    if not api_key:
        raise ValueError("GOOGLE_AI_API_KEY required for Gemini TTS")
    
    speed = config.audio.get("engines", {}).get("gemini-2.5-flash", {}).get("speed", 1.0)
    
    # Текст может быть в разных полях
    text = script.get("script") or script.get("narration_text") or script.get("hook", "")
    text = _sanitize_text_for_tts(text)
    
    if not text:
        logger.warning("No text found for shorts synthesis")
        text = "Гороскоп на сегодня."
    
    project_slug = str(config.project.get("name", "project")).replace(" ", "_")
    output_path = Path("output") / "audio" / project_slug / "shorts_main.wav"
    
    duration = await _synthesize_gemini_tts_async(api_key, text, output_path, speed)
    return str(output_path), duration


async def _synthesize_long_form_async(
    config: ProjectConfig,
    script: dict[str, Any],
    api_key: str
) -> tuple[dict[str, str], float]:
    """
    Synthesize long-form script (3 blocks: love, money, health).
    Returns (blocks_dict, total_duration_sec)
    """
    if not api_key:
        raise ValueError("GOOGLE_AI_API_KEY required for Gemini TTS")
    
    speed = config.audio.get("engines", {}).get("gemini-2.5-flash", {}).get("speed", 1.0)
    
    project_slug = str(config.project.get("name", "project")).replace(" ", "_")
    blocks = script.get("blocks", {})
    
    output_paths = {}
    total_duration = 0.0
    
    for block_name in ["love", "money", "health"]:
        text = blocks.get(block_name, f"Раздел {block_name}")
        text = _sanitize_text_for_tts(text)
        
        output_path = Path("output") / "audio" / project_slug / f"long_form_{block_name}.wav"
        duration = await _synthesize_gemini_tts_async(api_key, text, output_path, speed)
        
        output_paths[block_name] = str(output_path)
        total_duration += duration
    
    return output_paths, total_duration


async def _synthesize_ad_async(
    config: ProjectConfig,
    script: dict[str, Any],
    api_key: str
) -> tuple[str, float]:
    """
    Synthesize ad script using Gemini TTS.
    Returns (path, duration_sec)
    """
    if not api_key:
        raise ValueError("GOOGLE_AI_API_KEY required for Gemini TTS")
    
    speed = config.audio.get("engines", {}).get("gemini-2.5-flash", {}).get("speed", 1.0)
    
    text = script.get("narration_text") or script.get("script", "")
    text = _sanitize_text_for_tts(text)
    
    if not text:
        text = "Специальное предложение для вас."
    
    project_slug = str(config.project.get("name", "project")).replace(" ", "_")
    output_path = Path("output") / "audio" / project_slug / "ad_main.wav"
    
    duration = await _synthesize_gemini_tts_async(api_key, text, output_path, speed)
    return str(output_path), duration


# ============ MAIN FUNCTION (SYNC WRAPPER) ============

def synthesize(config: ProjectConfig, script: Any, mode: str, api_key: str = None) -> dict[str, Any]:
    """
    Main entry point for TTS synthesis using Gemini 2.5 Flash TTS.
    
    Args:
        config: ProjectConfig with audio settings
        script: Generated script dict
        mode: "shorts" | "long_form" | "ad"
        api_key: Google AI API key (required)
    
    Returns:
        Dict with audio paths and metadata
    """
    
    if not api_key:
        raise ValueError("GOOGLE_AI_API_KEY not provided. Set GOOGLE_AI_API_KEY environment variable.")
    
    try:
        # Run async synthesis
        if mode == "shorts":
            audio_path, duration = asyncio.run(_synthesize_shorts_async(config, script, api_key))
            blocks = {"main": audio_path}
            total_duration = duration
        
        elif mode == "long_form":
            blocks, total_duration = asyncio.run(_synthesize_long_form_async(config, script, api_key))
        
        elif mode == "ad":
            audio_path, duration = asyncio.run(_synthesize_ad_async(config, script, api_key))
            blocks = {"main": audio_path}
            total_duration = duration
        
        else:
            raise ValueError(f"Unknown mode: {mode}")
        
        return {
            "blocks": blocks,
            "background_music_path": None,  # Future: background music
            "sound_effects": {},  # Future: sound effects
            "engine_used": "gemini-2.5-flash-tts",
            "total_duration_sec": total_duration,
            "sample_rate": OUTPUT_SAMPLE_RATE,
            "channels": OUTPUT_CHANNELS,
        }
    
    except Exception as e:
        logger.error(f"❌ TTS synthesis failed: {e}")
        raise RuntimeError(f"TTS synthesis error: {e}") from e
