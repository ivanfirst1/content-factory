<?php
declare(strict_types=1);

namespace IvanFirst\ContentFactory;

use PDO;
use RuntimeException;

$configFile = dirname(__DIR__) . '/config/config.php';
if (!is_file($configFile)) {
    http_response_code(503);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => false, 'error' => 'API не настроен: создайте config/config.php по примеру config.example.php.'], JSON_UNESCAPED_UNICODE);
    exit;
}
$GLOBALS['ifcf_config'] = require $configFile;

final class Http
{
    public static function headers(): void
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    }

    public static function cors(): void
    {
        $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
        $allowed = (string) (($GLOBALS['ifcf_config']['app']['base_url'] ?? ''));
        $allowedHost = parse_url($allowed, PHP_URL_HOST);
        $originHost = parse_url($origin, PHP_URL_HOST);
        if ($origin !== '' && $allowedHost && $originHost && hash_equals((string) $allowedHost, (string) $originHost)) {
            header('Access-Control-Allow-Origin: ' . $origin);
            header('Access-Control-Allow-Credentials: true');
            header('Vary: Origin');
        }
        header('Access-Control-Allow-Headers: Content-Type, X-CSRF-Token');
        header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
            http_response_code(204);
            exit;
        }
    }

    public static function json(array $data, int $status = 200): never
    {
        http_response_code($status);
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    public static function error(string $message, int $status = 400): never
    {
        self::json(['ok' => false, 'error' => $message], $status);
    }

    public static function body(): array
    {
        $raw = file_get_contents('php://input') ?: '';
        if ($raw === '') return [];
        $data = json_decode($raw, true);
        if (!is_array($data)) self::error('Некорректный JSON.', 400);
        return $data;
    }
}

final class Database
{
    private static ?PDO $pdo = null;

    public static function connection(): PDO
    {
        if (self::$pdo instanceof PDO) return self::$pdo;
        $d = $GLOBALS['ifcf_config']['database'] ?? [];
        foreach (['host', 'name', 'user', 'password'] as $key) {
            if (!isset($d[$key]) || $d[$key] === '') throw new RuntimeException('Database configuration is incomplete.');
        }
        $dsn = sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', $d['host'], $d['name']);
        self::$pdo = new PDO($dsn, $d['user'], $d['password'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        return self::$pdo;
    }
}

final class Auth
{
    public function __construct(private PDO $db)
    {
        $app = $GLOBALS['ifcf_config']['app'] ?? [];
        session_name((string) ($app['session_name'] ?? 'IFCFSESSID'));
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        if (session_status() !== PHP_SESSION_ACTIVE) session_start();
    }

    public function setupFirstAdmin(array $input): never
    {
        $count = (int) $this->db->query('SELECT COUNT(*) FROM users')->fetchColumn();
        if ($count > 0) Http::error('Первоначальная настройка уже выполнена.', 409);
        $expected = (string) ($GLOBALS['ifcf_config']['app']['setup_key'] ?? '');
        $provided = (string) ($input['setup_key'] ?? '');
        if ($expected === '' || str_starts_with($expected, 'REPLACE_') || !hash_equals($expected, $provided)) {
            Http::error('Неверный ключ первоначальной настройки.', 403);
        }
        $email = strtolower(trim((string) ($input['email'] ?? '')));
        $password = (string) ($input['password'] ?? '');
        $name = trim((string) ($input['display_name'] ?? 'Администратор'));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 14 || $name === '') {
            Http::error('Укажите корректный email, имя и пароль не короче 14 символов.', 422);
        }
        $stmt = $this->db->prepare("INSERT INTO users(email,password_hash,display_name,role,is_active) VALUES(?,?,?,'admin',1)");
        $stmt->execute([$email, password_hash($password, PASSWORD_DEFAULT), $name]);
        Http::json(['ok' => true, 'message' => 'Администратор создан. Удалите setup_key из config.php и закройте endpoint первоначальной настройки.'], 201);
    }

    public function login(array $input): never
    {
        $email = strtolower(trim((string) ($input['email'] ?? '')));
        $password = (string) ($input['password'] ?? '');
        $ip = substr((string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown'), 0, 45);
        $rate = $this->db->prepare("SELECT COUNT(*) FROM login_attempts WHERE (email=? OR ip_address=?) AND attempted_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL 15 MINUTE)");
        $rate->execute([$email, $ip]);
        if ((int) $rate->fetchColumn() >= 10) Http::error('Слишком много попыток. Попробуйте через 15 минут.', 429);

        $stmt = $this->db->prepare('SELECT id,email,password_hash,display_name,role,is_active FROM users WHERE email=? LIMIT 1');
        $stmt->execute([$email]);
        $user = $stmt->fetch();
        $valid = $user && (int) $user['is_active'] === 1 && password_verify($password, $user['password_hash']);
        $log = $this->db->prepare('INSERT INTO login_attempts(email,ip_address,was_successful) VALUES(?,?,?)');
        $log->execute([$email, $ip, $valid ? 1 : 0]);
        if (!$valid) Http::error('Неверный email или пароль.', 401);

        session_regenerate_id(true);
        $_SESSION['user_id'] = (int) $user['id'];
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        $update = $this->db->prepare('UPDATE users SET last_login_at=UTC_TIMESTAMP() WHERE id=?');
        $update->execute([(int) $user['id']]);
        Http::json(['ok' => true, 'user' => $this->publicUser($user), 'csrf_token' => $_SESSION['csrf_token']]);
    }

    public function requireUser(): array
    {
        $id = (int) ($_SESSION['user_id'] ?? 0);
        if (!$id) Http::error('Требуется авторизация.', 401);
        $stmt = $this->db->prepare('SELECT id,email,display_name,role,is_active FROM users WHERE id=? LIMIT 1');
        $stmt->execute([$id]);
        $user = $stmt->fetch();
        if (!$user || (int) $user['is_active'] !== 1) {
            $this->logout();
        }
        return $this->publicUser($user);
    }

    public function csrfToken(): string
    {
        if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        return (string) $_SESSION['csrf_token'];
    }

    public function requireCsrf(): void
    {
        $token = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
        $known = (string) ($_SESSION['csrf_token'] ?? '');
        if ($token === '' || $known === '' || !hash_equals($known, $token)) Http::error('CSRF-проверка не пройдена.', 419);
    }

    public function logout(): never
    {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'] ?? '', (bool) $p['secure'], (bool) $p['httponly']);
        }
        session_destroy();
        Http::json(['ok' => true]);
    }

    private function publicUser(array $user): array
    {
        unset($user['password_hash']);
        $user['id'] = (int) $user['id'];
        unset($user['is_active']);
        return $user;
    }
}

final class Projects
{
    public function __construct(private PDO $db) {}

    public function all(): array
    {
        return $this->db->query("SELECT p.id,p.slug,p.name,p.description,p.content_mode,p.default_format,p.status,p.created_at,
            (SELECT COUNT(*) FROM jobs j WHERE j.project_id=p.id) AS jobs_total
            FROM projects p ORDER BY p.updated_at DESC")->fetchAll();
    }

    public function find(int $id): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM projects WHERE id=? LIMIT 1');
        $stmt->execute([$id]);
        return $stmt->fetch() ?: null;
    }

    public function create(array $input, int $userId): array
    {
        $name = trim((string) ($input['name'] ?? ''));
        $slug = strtolower(trim((string) ($input['slug'] ?? '')));
        $description = trim((string) ($input['description'] ?? ''));
        $mode = strtoupper(trim((string) ($input['content_mode'] ?? 'HOROSCOPE')));
        $format = (string) ($input['default_format'] ?? 'shorts');
        if ($name === '' || mb_strlen($name) > 160) Http::error('Название проекта обязательно (до 160 символов).', 422);
        if (!preg_match('/^[a-z0-9][a-z0-9_-]{1,79}$/', $slug)) Http::error('Slug: латинские буквы, цифры, дефис или подчёркивание (2–80 символов).', 422);
        if (!in_array($format, ['shorts','long_form','ad'], true)) Http::error('Недопустимый формат.', 422);
        $stmt = $this->db->prepare('INSERT INTO projects(slug,name,description,content_mode,default_format,created_by) VALUES(?,?,?,?,?,?)');
        try {
            $stmt->execute([$slug, $name, $description, $mode, $format, $userId]);
        } catch (\PDOException $e) {
            if ((string) $e->getCode() === '23000') Http::error('Проект с таким slug уже существует.', 409);
            throw $e;
        }
        return $this->find((int) $this->db->lastInsertId()) ?? [];
    }
}

final class GitHubActions
{
    public function dispatchGenerate(int $projectId, string $projectSlug, string $format, ?string $date, int $userId): array
    {
        $cfg = $GLOBALS['ifcf_config']['github'] ?? [];
        $token = (string) ($cfg['token'] ?? '');
        $repo = (string) ($cfg['repository'] ?? 'ivanfirst1/content-factory');
        $workflow = (string) ($cfg['workflow'] ?? 'generate-horoscope-video.yml');
        $ref = (string) ($cfg['ref'] ?? 'main');
        if ($token === '' || str_starts_with($token, 'YOUR_')) Http::error('GitHub Actions не настроен: добавьте токен в config.php.', 503);

        $inputs = ['format' => $format, 'project' => $projectSlug];
        if ($date) $inputs['date'] = $date;
        $url = 'https://api.github.com/repos/' . rawurlencode(explode('/', $repo)[0]) . '/' . rawurlencode(explode('/', $repo)[1]) . '/actions/workflows/' . rawurlencode($workflow) . '/dispatches';
        $payload = json_encode(['ref' => $ref, 'inputs' => $inputs], JSON_UNESCAPED_SLASHES);
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [
                'Accept: application/vnd.github+json',
                'Authorization: Bearer ' . $token,
                'X-GitHub-Api-Version: 2022-11-28',
                'Content-Type: application/json',
                'User-Agent: IvanFirst-Content-Factory',
            ],
            CURLOPT_TIMEOUT => 20,
        ]);
        $response = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        if ($response === false || $status < 200 || $status >= 300) {
            error_log('[IFCF GitHub] HTTP ' . $status . ' ' . $error . ' ' . (string) $response);
            Http::error('Не удалось запустить GitHub Actions. Проверьте токен и права workflow.', 502);
        }

        $stmt = Database::connection()->prepare("INSERT INTO jobs(project_id,user_id,job_type,status,format,target_date,workflow_file)
            VALUES(?,?, 'generate_video','queued',?,?,?)");
        $stmt->execute([$projectId, $userId, $format, $date, $workflow]);
        return ['id' => (int) Database::connection()->lastInsertId(), 'status' => 'queued', 'workflow' => $workflow, 'message' => 'Задача отправлена в GitHub Actions.'];
    }
}
