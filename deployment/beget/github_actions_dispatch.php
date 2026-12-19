<?php
declare(strict_types=1);

/** Dispatch an already-created queued job to the platform workflow. */
function cfDispatchPlatformJob(PDO $pdo, string $githubToken, string $repository, string $ref, string $jobId, string $projectSlug, string $format, ?string $targetDate): array {
    if (!preg_match('/^[a-f0-9-]{36}$/i', $jobId)) throw new InvalidArgumentException('Invalid job UUID.');
    if (!preg_match('/^[A-Za-z0-9_.-]+\/[A-Za-z0-9_.-]+$/', $repository)) throw new InvalidArgumentException('Invalid repository.');
    if (!preg_match('/^[A-Za-z0-9_.\/-]{1,120}$/', $ref)) throw new InvalidArgumentException('Invalid Git ref.');
    if (!preg_match('/^[A-Za-z0-9_-]{1,80}$/', $projectSlug)) throw new InvalidArgumentException('Invalid project slug.');
    if (!in_array($format, ['shorts','long_form','ad'], true)) throw new InvalidArgumentException('Invalid format.');
    if ($targetDate !== null && $targetDate !== '') { $d = DateTimeImmutable::createFromFormat('!Y-m-d', $targetDate); if (!$d || $d->format('Y-m-d') !== $targetDate) throw new InvalidArgumentException('Invalid date.'); }
    if ($githubToken === '') throw new RuntimeException('GitHub token is not configured.');
    $q = $pdo->prepare("UPDATE jobs SET status='dispatching' WHERE id=? AND status='queued'"); $q->execute([$jobId]);
    if ($q->rowCount() !== 1) throw new RuntimeException('Job is not queued or was already dispatched.');
    $url = 'https://api.github.com/repos/' . $repository . '/actions/workflows/run-platform-job.yml/dispatches';
    $payload = json_encode(['ref'=>$ref,'inputs'=>['job_id'=>$jobId,'project'=>$projectSlug,'format'=>$format,'date'=>$targetDate ?? '']], JSON_UNESCAPED_SLASHES);
    $ch = curl_init($url); curl_setopt_array($ch, [CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$payload,CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_TIMEOUT=>25,CURLOPT_HTTPHEADER=>['Accept: application/vnd.github+json','Authorization: Bearer '.$githubToken,'X-GitHub-Api-Version: 2022-11-28','Content-Type: application/json','User-Agent: IvanFirst-ContentFactory']]);
    $body = curl_exec($ch); $curlError = curl_error($ch); $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    if ($body === false || $status !== 204) { $message = $body === false ? 'GitHub request failed: '.$curlError : 'GitHub dispatch returned HTTP '.$status; $fail=$pdo->prepare("UPDATE jobs SET status='failed',error_text=? WHERE id=? AND status='dispatching'"); $fail->execute([substr($message,0,4000),$jobId]); throw new RuntimeException($message); }
    return ['dispatched'=>true,'http_status'=>$status];
}
