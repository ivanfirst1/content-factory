<?php
declare(strict_types=1);

$configPath = dirname(__DIR__, 3) . '/private/config.php';
if (!is_file($configPath)) {
    http_response_code(503);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => false, 'error' => ['code' => 'SERVER_NOT_CONFIGURED', 'message' => 'Server configuration is missing.']], JSON_UNESCAPED_UNICODE);
    exit;
}
$config = require $configPath;
date_default_timezone_set($config['app']['timezone'] ?? 'UTC');

$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
$allowedOrigin = $config['security']['allowed_origin'] ?? '';
if ($origin !== '' && hash_equals($allowedOrigin, $origin)) {
    header('Access-Control-Allow-Origin: ' . $allowedOrigin);
    header('Access-Control-Allow-Credentials: true');
    header('Vary: Origin');
}
header('Access-Control-Allow-Methods: GET, POST, PATCH, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, X-CSRF-Token, X-Request-Id');
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

function respond(int $status, array $payload): never {
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
$requestPathForBody = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$isRawWorkerUpload = preg_match('#^/api/v1/worker/jobs/[a-f0-9-]{36}/asset$#i', $requestPathForBody) === 1;
$GLOBALS['cf_raw_body'] = $isRawWorkerUpload ? '' : (file_get_contents('php://input') ?: '');
function body(): array {
    $raw = $GLOBALS['cf_raw_body'] ?? '';
    if ($raw === '') return [];
    $data = json_decode($raw, true);
    if (!is_array($data)) respond(400, ['ok'=>false,'error'=>['code'=>'INVALID_JSON','message'=>'Request body must be a JSON object.']]);
    return $data;
}
function db(array $c): PDO {
    static $pdo = null;
    if ($pdo instanceof PDO) return $pdo;
    $d = $c['database'];
    $dsn = sprintf('mysql:host=%s;dbname=%s;charset=%s', $d['host'], $d['name'], $d['charset'] ?? 'utf8mb4');
    $pdo = new PDO($dsn, $d['user'], $d['password'], [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES=>false]);
    return $pdo;
}
function currentUser(PDO $pdo): ?array {
    if (empty($_SESSION['user_id'])) return null;
    $q = $pdo->prepare('SELECT id,email,display_name,role FROM users WHERE id=? AND is_active=1 LIMIT 1');
    $q->execute([(int)$_SESSION['user_id']]);
    return $q->fetch() ?: null;
}
function requireAuth(PDO $pdo): array {
    $u = currentUser($pdo);
    if (!$u) respond(401, ['ok'=>false,'error'=>['code'=>'UNAUTHENTICATED','message'=>'Please sign in.']]);
    return $u;
}
function requireCsrf(): void {
    $sent = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    $saved = $_SESSION['csrf'] ?? '';
    if (!$sent || !$saved || !hash_equals($saved, $sent)) respond(419, ['ok'=>false,'error'=>['code'=>'CSRF_FAILED','message'=>'Refresh the page and try again.']]);
}
function audit(PDO $pdo, ?int $userId, string $action, ?string $type=null, ?string $id=null, array $details=[]): void {
    $q=$pdo->prepare('INSERT INTO audit_logs(user_id,action,entity_type,entity_id,ip_address,details_json) VALUES(?,?,?,?,?,?)');
    $q->execute([$userId,$action,$type,$id,$_SERVER['REMOTE_ADDR']??null,json_encode($details,JSON_UNESCAPED_UNICODE)]);
}
function jsonColumn(?string $value): array { if (!$value) return []; $v=json_decode($value,true); return is_array($v)?$v:[]; }

try {
    $sessionName = $config['app']['session_name'] ?? 'IVANFIRST_CF_SESSION';
    session_name($sessionName);
    session_set_cookie_params(['lifetime'=>0,'path'=>'/','secure'=>true,'httponly'=>true,'samesite'=>'Lax']);
    session_start();
    $pdo = db($config);
    $method = $_SERVER['REQUEST_METHOD'];
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
    $prefix = '/api/v1';
    $route = '/' . trim(substr($path, strlen($prefix)), '/');
    if ($route === '//') $route = '/';
    require_once __DIR__ . '/github_actions_dispatch.php';
    require __DIR__ . '/worker_payload_handler.php';
    require __DIR__ . '/worker_asset_upload_handler.php';
    $data = in_array($method,['POST','PATCH','DELETE'],true) ? body() : [];

    if ($route === '/health' && $method === 'GET') {
        $pdo->query('SELECT 1');
        respond(200,['ok'=>true,'service'=>'IvanFirst Content Factory API','database'=>'connected','php'=>PHP_VERSION]);
    }

    if ($route === '/auth/login' && $method === 'POST') {
        $email = strtolower(trim((string)($data['email'] ?? '')));
        $password = (string)($data['password'] ?? '');
        if (!filter_var($email,FILTER_VALIDATE_EMAIL) || $password === '') respond(422,['ok'=>false,'error'=>['code'=>'VALIDATION','message'=>'Enter a valid email and password.']]);
        $q=$pdo->prepare('SELECT id,email,password_hash,display_name,role FROM users WHERE email=? AND is_active=1 LIMIT 1'); $q->execute([$email]); $row=$q->fetch();
        if (!$row || !password_verify($password,$row['password_hash'])) respond(401,['ok'=>false,'error'=>['code'=>'LOGIN_FAILED','message'=>'Email or password is incorrect.']]);
        session_regenerate_id(true); $_SESSION['user_id']=(int)$row['id']; $_SESSION['csrf']=bin2hex(random_bytes(32));
        $pdo->prepare('UPDATE users SET last_login_at=NOW() WHERE id=?')->execute([$row['id']]); audit($pdo,(int)$row['id'],'auth.login');
        unset($row['password_hash']); $row['csrf_token']=$_SESSION['csrf']; respond(200,['ok'=>true,'user'=>$row]);
    }
    if ($route === '/auth/me' && $method === 'GET') {
        $u=requireAuth($pdo); $u['csrf_token']=$_SESSION['csrf'] ?? ''; respond(200,['ok'=>true,'user'=>$u]);
    }
    if ($route === '/auth/logout' && $method === 'POST') {
        requireAuth($pdo); requireCsrf(); $_SESSION=[]; session_destroy(); respond(200,['ok'=>true]);
    }

    // HMAC callback: verify and update the job atomically. Uses only the existing
    // webhook_events columns (event_key, event_type, processed_at).
    if ($route === '/webhooks/github' && $method === 'POST') {
        $raw = $GLOBALS['cf_raw_body'] ?? '';
        $secret = (string)($config['security']['github_webhook_secret'] ?? '');
        $signature = (string)($_SERVER['HTTP_X_CF_SIGNATURE'] ?? '');
        if ($secret === '' || $signature === '' || !hash_equals(hash_hmac('sha256', $raw, $secret), $signature)) {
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
                $q = $pdo->prepare('INSERT INTO webhook_events(event_key,event_type) VALUES(?,?)');
                $q->execute([$eventKey, 'github.job.'.$status]);
            } catch (PDOException $e) {
                if ((string)$e->getCode() === '23000') {
                    $pdo->rollBack();
                    respond(200, ['ok'=>true,'duplicate'=>true]);
                }
                throw $e;
            }
            $terminal = in_array($job['status'], ['succeeded','failed','cancelled'], true);
            if (!$terminal) {
                $resultJson = array_key_exists('result', $event)
                    ? json_encode($event['result'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;
                $errorText = array_key_exists('error', $event) ? substr((string)$event['error'], 0, 60000) : null;
                $runId = isset($event['github_run_id']) ? (int)$event['github_run_id'] : null;
                $runUrl = isset($event['github_run_url']) ? substr((string)$event['github_run_url'], 0, 500) : null;
                $q = $pdo->prepare(
                    'UPDATE jobs SET status=?, result_json=COALESCE(?,result_json), error_text=COALESCE(?,error_text), '.
                    'github_run_id=COALESCE(?,github_run_id), github_run_url=COALESCE(?,github_run_url), '.
                    'started_at=IF(?="running",COALESCE(started_at,NOW()),started_at), '.
                    'finished_at=IF(? IN ("succeeded","failed"),COALESCE(finished_at,NOW()),finished_at) WHERE id=?'
                );
                $q->execute([$status,$resultJson,$errorText,$runId,$runUrl,$status,$status,$jobId]);
            }
            $pdo->prepare('UPDATE webhook_events SET processed_at=NOW() WHERE event_key=?')->execute([$eventKey]);
            $pdo->commit();
            respond(200, ['ok'=>true,'job_id'=>$jobId,'status'=>$terminal ? $job['status'] : $status]);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    $user=requireAuth($pdo);
    if ($method !== 'GET') requireCsrf();

    if (preg_match('#^/assets/([0-9]+)/download$#', $route, $assetMatch) && $method === 'GET') {
        $q = $pdo->prepare(
            "SELECT a.filename,a.relative_path,a.mime_type,a.size_bytes FROM assets a ".
            "INNER JOIN jobs j ON j.id=a.job_id INNER JOIN projects p ON p.id=j.project_id ".
            "WHERE a.id=? AND a.status='ready' AND p.owner_id=? LIMIT 1"
        );
        $q->execute([(int)$assetMatch[1], (int)$user['id']]);
        $asset = $q->fetch(PDO::FETCH_ASSOC);
        if (!$asset) respond(404, ['ok'=>false,'error'=>['code'=>'ASSET_NOT_FOUND','message'=>'Asset not found.']]);
        $storageRoot = realpath(dirname(__DIR__, 3) . '/private/storage/content-factory');
        $filePath = $storageRoot ? realpath($storageRoot . '/' . ltrim((string)$asset['relative_path'], '/')) : false;
        if (!$storageRoot || !$filePath || strpos($filePath, $storageRoot . DIRECTORY_SEPARATOR) !== 0 || !is_file($filePath)) {
            respond(404, ['ok'=>false,'error'=>['code'=>'ASSET_FILE_NOT_FOUND','message'=>'Stored media file is unavailable.']]);
        }
        $filename = preg_replace('/[^A-Za-z0-9._-]/', '_', (string)$asset['filename']) ?: 'video.mp4';
        header('Content-Type: ' . ((string)$asset['mime_type'] ?: 'application/octet-stream'));
        header('Content-Length: ' . (string)filesize($filePath));
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('X-Content-Type-Options: nosniff');
        readfile($filePath);
        exit;
    }

    if ($route === '/projects' && $method === 'GET') {
        $q=$pdo->prepare('SELECT id,name,slug,mode,description,status,created_at,updated_at FROM projects WHERE owner_id=? ORDER BY updated_at DESC'); $q->execute([$user['id']]); respond(200,['ok'=>true,'items'=>$q->fetchAll()]);
    }
    if ($route === '/projects' && $method === 'POST') {
        $name=trim((string)($data['name']??'')); $mode=strtoupper((string)($data['mode']??'PREDATOR'));
        if ($name==='' || mb_strlen($name)>160) respond(422,['ok'=>false,'error'=>['code'=>'VALIDATION','message'=>'Project name is required (max 160 characters).']]);
        if (!in_array($mode,['PREDATOR','CHRISTIAN','HOROSCOPE','VITALITY','CUSTOM'],true)) respond(422,['ok'=>false,'error'=>['code'=>'VALIDATION','message'=>'Unsupported project mode.']]);
        $slug=trim(preg_replace('/[^a-z0-9-]+/','-',strtolower(iconv('UTF-8','ASCII//TRANSLIT//IGNORE',$name))),'-'); $slug=($slug?:'project').'-'.bin2hex(random_bytes(3));
        $q=$pdo->prepare('INSERT INTO projects(owner_id,name,slug,mode,description,config_json) VALUES(?,?,?,?,?,?)'); $q->execute([$user['id'],$name,$slug,$mode,substr((string)($data['description']??''),0,5000),isset($data['config'])?json_encode($data['config'],JSON_UNESCAPED_UNICODE):null]);
        $id=(int)$pdo->lastInsertId(); audit($pdo,(int)$user['id'],'project.created','project',(string)$id); respond(201,['ok'=>true,'id'=>$id,'slug'=>$slug]);
    }
    if ($route === '/jobs' && $method === 'GET') {
        $limit=max(1,min(100,(int)($_GET['limit']??30))); $q=$pdo->prepare('SELECT j.id,j.project_id,p.name AS project_name,j.type,j.mode,j.format,j.language,j.status,j.error_text,j.github_run_url,j.started_at,j.finished_at,j.created_at FROM jobs j JOIN projects p ON p.id=j.project_id WHERE p.owner_id=? ORDER BY j.created_at DESC LIMIT '.$limit); $q->execute([$user['id']]); respond(200,['ok'=>true,'items'=>$q->fetchAll()]);
    }
    if ($route === '/jobs' && $method === 'POST') {
        $projectId=(int)($data['project_id']??0); $mode=strtoupper((string)($data['mode']??'PREDATOR')); $format=strtoupper((string)($data['format']??'VERTICAL')); $language=strtoupper((string)($data['language']??'RUSSIAN'));
        $q=$pdo->prepare('SELECT id,config_json FROM projects WHERE id=? AND owner_id=? AND status="active"'); $q->execute([$projectId,$user['id']]); $project=$q->fetch();
        if (!$project) respond(404,['ok'=>false,'error'=>['code'=>'PROJECT_NOT_FOUND','message'=>'Active project not found.']]);
        if (!in_array($mode,['PREDATOR','CHRISTIAN','HOROSCOPE','VITALITY','CUSTOM'],true) || !in_array($format,['VERTICAL','HORIZONTAL'],true) || !in_array($language,['RUSSIAN','ENGLISH'],true)) respond(422,['ok'=>false,'error'=>['code'=>'VALIDATION','message'=>'Invalid mode, format or language.']]);
        $days=max(1,min(30,(int)($data['days']??1)));
        if ($days !== 1) respond(422,['ok'=>false,'error'=>['code'=>'UNSUPPORTED_DAYS','message'=>'This workflow currently creates one video per job. Set days to 1.']]);
        $contentType=strtolower(trim((string)($data['content_type']??'shorts')));
        if (!in_array($contentType,['shorts','short','long_form','longform','video','ad'],true)) respond(422,['ok'=>false,'error'=>['code'=>'VALIDATION','message'=>'Unsupported content_type.']]);
        if (in_array($contentType,['shorts','short'],true) && $format!=='VERTICAL') respond(422,['ok'=>false,'error'=>['code'=>'FORMAT_MISMATCH','message'=>'Shorts require VERTICAL format.']]);
        if (in_array($contentType,['long_form','longform','video'],true) && $format!=='HORIZONTAL') respond(422,['ok'=>false,'error'=>['code'=>'FORMAT_MISMATCH','message'=>'Long-form videos require HORIZONTAL format.']]);
        if ($contentType==='ad' && $format!=='VERTICAL') respond(422,['ok'=>false,'error'=>['code'=>'FORMAT_MISMATCH','message'=>'Ads currently require VERTICAL format.']]);
        $input=['topic'=>substr((string)($data['topic']??''),0,500),'days'=>1,'content_type'=>$contentType,'target_date'=>(string)($data['target_date']??date('Y-m-d')),'options'=>$data['options']??new stdClass()];
        if (!preg_match('/^\\d{4}-\\d{2}-\\d{2}$/',$input['target_date'])) respond(422,['ok'=>false,'error'=>['code'=>'VALIDATION','message'=>'target_date must use YYYY-MM-DD.']]);
        $projectConfig=json_decode((string)$project['config_json'],true);
        $projectFolder=is_array($projectConfig)?(string)($projectConfig['project']['folder']??''):'';
        if (!is_array($projectConfig) || empty($projectConfig['project']['name']) || !preg_match('/^[A-Za-z0-9_-]{1,80}$/',$projectFolder) || empty($projectConfig['generation']['prompt_files'])) {
            respond(422,['ok'=>false,'error'=>['code'=>'PROJECT_CONFIG_INVALID','message'=>'Project config must include project.name, project.folder and generation.prompt_files.']]);
        }
        $jobId=sprintf('%04x%04x-%04x-%04x-%04x-%04x%04x%04x',random_int(0,65535),random_int(0,65535),random_int(0,65535),random_int(16384,20479),random_int(32768,49151),random_int(0,65535),random_int(0,65535),random_int(0,65535));
        $q=$pdo->prepare('INSERT INTO jobs(id,project_id,created_by,type,mode,format,language,status,input_json) VALUES(?,?,?,?,?,?,?,"queued",?)');
        $q->execute([$jobId,$projectId,$user['id'],'video_generation',$mode,$format,$language,json_encode($input,JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
        audit($pdo,(int)$user['id'],'job.created','job',$jobId);
        $gh=$config['github'] ?? [];
        try {
            cfDispatchPlatformJob($pdo,(string)($gh['actions_token']??''),(string)($gh['repository']??'ivanfirst1/content-factory'),(string)($gh['workflow_ref']??'main'),$jobId);
            respond(201,['ok'=>true,'job_id'=>$jobId,'status'=>'dispatching','message'=>'Job dispatched to GitHub Actions.']);
        } catch (Throwable $dispatchError) {
            error_log('[IvanFirst CF dispatch] '.$dispatchError->getMessage());
            respond(502,['ok'=>false,'job_id'=>$jobId,'status'=>'failed','error'=>['code'=>'DISPATCH_FAILED','message'=>'Job was saved but GitHub Actions could not be started. Check server GitHub integration settings.']]);
        }
    }
    if (preg_match('#^/jobs/([a-f0-9-]{36})$#i',$route,$m) && $method==='GET') {
        $q=$pdo->prepare('SELECT j.*,p.name AS project_name FROM jobs j JOIN projects p ON p.id=j.project_id WHERE j.id=? AND p.owner_id=?'); $q->execute([$m[1],$user['id']]); $job=$q->fetch(); if (!$job) respond(404,['ok'=>false,'error'=>['code'=>'JOB_NOT_FOUND','message'=>'Job not found.']]); $job['input']=jsonColumn($job['input_json']); $job['result']=jsonColumn($job['result_json']); unset($job['input_json'],$job['result_json']); respond(200,['ok'=>true,'job'=>$job]);
    }
    respond(404,['ok'=>false,'error'=>['code'=>'NOT_FOUND','message'=>'API route not found.']]);
} catch (Throwable $e) {
    error_log('[IvanFirst CF API] '.$e->getMessage());
    $debug=!empty($config['app']['debug']);
    respond(500,['ok'=>false,'error'=>['code'=>'SERVER_ERROR','message'=>$debug?$e->getMessage():'Internal server error.']]);
}