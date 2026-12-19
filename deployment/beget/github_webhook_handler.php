<?php
// Drop-in handler body for the existing /webhooks/github route.
// Expects $pdo, $config, $GLOBALS['cf_raw_body'], $method, $route and respond().

if ($route === '/webhooks/github' && $method === 'POST') {
    $raw = $GLOBALS['cf_raw_body'] ?? '';
    $secret = (string)($config['security']['github_webhook_secret'] ?? '');
    $signature = (string)($_SERVER['HTTP_X_CF_SIGNATURE'] ?? '');

    if ($secret === '' || $signature === '') {
        respond(401, ['ok'=>false,'error'=>['code'=>'BAD_SIGNATURE','message'=>'Callback authentication is not configured.']]);
    }
    if (!hash_equals(hash_hmac('sha256', $raw, $secret), $signature)) {
        respond(401, ['ok'=>false,'error'=>['code'=>'BAD_SIGNATURE','message'=>'Invalid callback signature.']]);
    }

    $event = json_decode($raw, true);
    if (!is_array($event)) respond(400, ['ok'=>false,'error'=>['code'=>'INVALID_JSON','message'=>'Invalid event body.']]);

    $eventKey = trim((string)($event['event_id'] ?? ''));
    $jobId = strtolower(trim((string)($event['job_id'] ?? '')));
    $status = strtolower(trim((string)($event['status'] ?? '')));
    if ($eventKey === '' || mb_strlen($eventKey) > 190 || !preg_match('/^[a-f0-9-]{36}$/', $jobId)) {
        respond(422, ['ok'=>false,'error'=>['code'=>'INVALID_EVENT','message'=>'A valid event_id and job_id are required.']]);
    }
    if (!in_array($status, ['running','succeeded','failed'], true)) {
        respond(422, ['ok'=>false,'error'=>['code'=>'INVALID_STATUS','message'=>'Unsupported job status.']]);
    }

    $resultJson = array_key_exists('result', $event)
        ? json_encode($event['result'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;
    $errorText = array_key_exists('error', $event) ? substr((string)$event['error'], 0, 60000) : null;
    $runId = isset($event['github_run_id']) ? (int)$event['github_run_id'] : null;
    $runUrl = isset($event['github_run_url']) ? substr((string)$event['github_run_url'], 0, 500) : null;

    try {
        $pdo->beginTransaction();
        $q = $pdo->prepare('SELECT id,status FROM jobs WHERE id=? FOR UPDATE');
        $q->execute([$jobId]);
        $job = $q->fetch();
        if (!$job) {
            $pdo->rollBack();
            respond(404, ['ok'=>false,'error'=>['code'=>'JOB_NOT_FOUND','message'=>'Job not found.']]);
        }

        try {
            $q = $pdo->prepare('INSERT INTO webhook_events(event_key,event_type,status,payload_json,received_at) VALUES(?,?, "processing", ?, NOW())');
            $q->execute([$eventKey, 'github.job.'.$status, json_encode($event, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
        } catch (PDOException $e) {
            if ((string)$e->getCode() === '23000') {
                $pdo->rollBack();
                respond(200, ['ok'=>true,'duplicate'=>true]);
            }
            throw $e;
        }

        $terminal = in_array($job['status'], ['succeeded','failed','cancelled'], true);
        if (!$terminal || $status === $job['status']) {
            $q = $pdo->prepare(
                'UPDATE jobs SET status=?, result_json=COALESCE(?,result_json), error_text=COALESCE(?,error_text), '.
                'github_run_id=COALESCE(?,github_run_id), github_run_url=COALESCE(?,github_run_url), '.
                'started_at=IF(?="running",COALESCE(started_at,NOW()),started_at), '.
                'finished_at=IF(? IN ("succeeded","failed"),COALESCE(finished_at,NOW()),finished_at) WHERE id=?'
            );
            $q->execute([$status,$resultJson,$errorText,$runId,$runUrl,$status,$status,$jobId]);
        }

        $q = $pdo->prepare('UPDATE webhook_events SET status="processed",processed_at=NOW(),error_text=NULL WHERE event_key=?');
        $q->execute([$eventKey]);
        $pdo->commit();
        respond(200, ['ok'=>true,'job_id'=>$jobId,'status'=>$terminal ? $job['status'] : $status]);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}
