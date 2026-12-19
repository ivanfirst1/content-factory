<?php
declare(strict_types=1);

/**
 * HMAC-authenticated raw MP4 upload from the GitHub Actions runner.
 * Stores media under the account's private/ directory, outside public_html.
 * Signature: HMAC-SHA256(timestamp + "\nPOST\n" + path + "\n" + sha256 + "\n").
 */
if ($method === 'POST' && preg_match('#^/worker/jobs/([a-f0-9-]{36})/asset$#i', $route, $m)) {
    @set_time_limit(0);
    $jobId = strtolower($m[1]);
    $secret = (string)($config['security']['github_webhook_secret'] ?? '');
    $timestamp = (string)($_SERVER['HTTP_X_CF_TIMESTAMP'] ?? '');
    $signature = (string)($_SERVER['HTTP_X_CF_SIGNATURE'] ?? '');
    $claimedHash = strtolower((string)($_SERVER['HTTP_X_CF_SHA256'] ?? ''));
    $path = '/api/v1/worker/jobs/' . $jobId . '/asset';
    $maxBytes = 500 * 1024 * 1024;
    $contentLength = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);

    if ($secret === '' || !preg_match('/^[0-9]{10}$/', $timestamp)
        || abs(time() - (int)$timestamp) > 300
        || !preg_match('/^[a-f0-9]{64}$/', $claimedHash) || $signature === '') {
        respond(401, ['ok'=>false,'error'=>['code'=>'BAD_SIGNATURE','message'=>'Invalid worker authentication.']]);
    }
    if ($contentLength < 1 || $contentLength > $maxBytes) {
        respond(413, ['ok'=>false,'error'=>['code'=>'INVALID_SIZE','message'=>'Video must be between 1 byte and 500 MB.']]);
    }

    $tmp = tempnam(sys_get_temp_dir(), 'cf-video-');
    if ($tmp === false) respond(500, ['ok'=>false,'error'=>['code'=>'TEMP_STORAGE_FAILED','message'=>'Could not allocate temporary storage.']]);
    try {
        $in = fopen('php://input', 'rb');
        $out = fopen($tmp, 'wb');
        if ($in === false || $out === false) throw new RuntimeException('Could not open upload streams.');
        $copied = stream_copy_to_stream($in, $out, $maxBytes + 1);
        fclose($in); fclose($out);
        if ($copied === false || $copied !== $contentLength || $copied > $maxBytes) {
            @unlink($tmp); respond(400, ['ok'=>false,'error'=>['code'=>'UPLOAD_LENGTH_MISMATCH','message'=>'Uploaded file size does not match Content-Length.']]);
        }
        $actualHash = hash_file('sha256', $tmp);
        $canonical = $timestamp . "\nPOST\n" . $path . "\n" . $actualHash . "\n";
        $expected = hash_hmac('sha256', $canonical, $secret);
        if (!hash_equals($claimedHash, $actualHash) || !hash_equals($expected, $signature)) {
            @unlink($tmp); respond(401, ['ok'=>false,'error'=>['code'=>'BAD_SIGNATURE','message'=>'Upload signature or checksum is invalid.']]);
        }
        $fh = fopen($tmp, 'rb');
        if ($fh === false) throw new RuntimeException('Could not inspect uploaded video.');
        fseek($fh, 4); $ftyp = fread($fh, 4); fclose($fh);
        if ($ftyp !== 'ftyp') { @unlink($tmp); respond(415, ['ok'=>false,'error'=>['code'=>'INVALID_MEDIA','message'=>'Only MP4 video files are accepted.']]); }

        $q = $pdo->prepare('SELECT id,status FROM jobs WHERE id=? LIMIT 1');
        $q->execute([$jobId]);
        $job = $q->fetch(PDO::FETCH_ASSOC);
        if (!$job) { @unlink($tmp); respond(404, ['ok'=>false,'error'=>['code'=>'JOB_NOT_FOUND','message'=>'Job not found.']]); }
        if (!in_array($job['status'], ['dispatching','running'], true)) {
            @unlink($tmp);
            respond(409, ['ok'=>false,'error'=>['code'=>'JOB_NOT_ACTIVE','message'=>'Video upload is accepted only while the job is running.']]);
        }

        $existing = $pdo->prepare("SELECT id,sha256,relative_path FROM assets WHERE job_id=? AND kind='video' ORDER BY id DESC LIMIT 1");
        $existing->execute([$jobId]);
        $asset = $existing->fetch(PDO::FETCH_ASSOC);
        if ($asset) {
            if (hash_equals((string)$asset['sha256'], $actualHash)) {
                @unlink($tmp); respond(200, ['ok'=>true,'duplicate'=>true,'asset'=>['id'=>(int)$asset['id'],'sha256'=>$actualHash,'relative_path'=>$asset['relative_path'],'download_url'=>'/api/v1/assets/'.(int)$asset['id'].'/download']]);
            }
            @unlink($tmp); respond(409, ['ok'=>false,'error'=>['code'=>'ASSET_ALREADY_EXISTS','message'=>'A different video is already registered for this job.']]);
        }

        $root = dirname(__DIR__, 3) . '/private/storage/content-factory';
        $dir = $root . '/videos/' . $jobId;
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new RuntimeException('Could not create private video storage directory.');
        }
        $filename = 'video.mp4';
        $absolute = $dir . '/' . $filename;
        if (!rename($tmp, $absolute)) throw new RuntimeException('Could not move video into private storage.');
        @chmod($absolute, 0640);
        $relative = 'videos/' . $jobId . '/' . $filename;
        $mime = 'video/mp4';

        try {
            $pdo->beginTransaction();
            $ins = $pdo->prepare("INSERT INTO assets(job_id,kind,status,filename,relative_path,mime_type,size_bytes,sha256,metadata_json) VALUES(?,'video','ready',?,?,?,?,?,?)");
            $ins->execute([$jobId,$filename,$relative,$mime,$contentLength,$actualHash,json_encode(['storage'=>'private','source'=>'github-actions'],JSON_UNESCAPED_SLASHES)]);
            $assetId = (int)$pdo->lastInsertId();
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            @unlink($absolute);
            throw $e;
        }
        respond(201, ['ok'=>true,'asset'=>['id'=>$assetId,'job_id'=>$jobId,'kind'=>'video','status'=>'ready','filename'=>$filename,'relative_path'=>$relative,'mime_type'=>$mime,'size_bytes'=>$contentLength,'sha256'=>$actualHash,'download_url'=>'/api/v1/assets/'.$assetId.'/download']]);
    } finally {
        if (is_file($tmp)) @unlink($tmp);
    }
}
