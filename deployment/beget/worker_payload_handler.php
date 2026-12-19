<?php
declare(strict_types=1);

/**
 * Include before the normal authenticated API routes.
 * Requires $pdo, $config, $method, $route and respond().
 * GET /worker/jobs/{uuid} is callable only by the Actions runner with HMAC.
 */
if ($method === 'GET' && preg_match('#^/worker/jobs/([a-f0-9-]{36})$#i', $route, $m)) {
    $secret = (string)($config['security']['github_webhook_secret'] ?? '');
    $timestamp = (string)($_SERVER['HTTP_X_CF_TIMESTAMP'] ?? '');
    $signature = (string)($_SERVER['HTTP_X_CF_SIGNATURE'] ?? '');
    $path = '/api/v1/worker/jobs/' . strtolower($m[1]);

    if ($secret === '' || !preg_match('/^[0-9]{10}$/', $timestamp)
        || abs(time() - (int)$timestamp) > 300 || $signature === '') {
        respond(401, ['ok'=>false,'error'=>['code'=>'BAD_SIGNATURE','message'=>'Invalid worker authentication.']]);
    }
    $canonical = $timestamp . "\nGET\n" . $path . "\n";
    $expected = hash_hmac('sha256', $canonical, $secret);
    if (!hash_equals($expected, $signature)) {
        respond(401, ['ok'=>false,'error'=>['code'=>'BAD_SIGNATURE','message'=>'Invalid worker signature.']]);
    }

    $q = $pdo->prepare(
        'SELECT j.id,j.project_id,j.mode,j.format,j.language,j.status,j.input_json,'
        . 'p.slug,p.config_json FROM jobs j INNER JOIN projects p ON p.id=j.project_id WHERE j.id=? LIMIT 1'
    );
    $q->execute([strtolower($m[1])]);
    $row = $q->fetch(PDO::FETCH_ASSOC);
    if (!$row) respond(404, ['ok'=>false,'error'=>['code'=>'JOB_NOT_FOUND','message'=>'Job not found.']]);
    if (!in_array($row['status'], ['dispatching','running'], true)) {
        respond(409, ['ok'=>false,'error'=>['code'=>'JOB_NOT_DISPATCHED','message'=>'Job is not in a runnable state.']]);
    }
    $projectConfig = json_decode((string)$row['config_json'], true);
    $jobInput = json_decode((string)$row['input_json'], true);
    if (!is_array($projectConfig) || !$projectConfig || !is_array($jobInput)) {
        respond(422, ['ok'=>false,'error'=>['code'=>'INVALID_JOB_CONFIG','message'=>'Project or job configuration is invalid.']]);
    }
    respond(200, ['ok'=>true,'payload'=>[
        'job'=>[
            'id'=>$row['id'],'project_id'=>(int)$row['project_id'],'mode'=>$row['mode'],
            'format'=>$row['format'],'language'=>$row['language'],'status'=>$row['status'],'input'=>$jobInput
        ],
        'project'=>['slug'=>$row['slug'],'config'=>$projectConfig]
    ]]);
}
