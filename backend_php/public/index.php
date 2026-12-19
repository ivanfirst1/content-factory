<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';

use IvanFirst\ContentFactory\Auth;
use IvanFirst\ContentFactory\Database;
use IvanFirst\ContentFactory\GitHubActions;
use IvanFirst\ContentFactory\Http;
use IvanFirst\ContentFactory\Projects;

Http::cors();
Http::headers();

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$base = rtrim((string) (getenv('IFCF_API_PREFIX') ?: '/api/v1'), '/');
$path = '/' . ltrim(substr($path, strlen($base)), '/');
$path = $path === '/' ? '/' : rtrim($path, '/');

try {
    $db = Database::connection();

    if ($method === 'GET' && $path === '/health') {
        $db->query('SELECT 1');
        Http::json(['ok' => true, 'service' => 'IvanFirst Content Factory API', 'database' => 'connected']);
    }

    $auth = new Auth($db);

    if ($method === 'POST' && $path === '/auth/setup') {
        $auth->setupFirstAdmin(Http::body());
    }
    if ($method === 'POST' && $path === '/auth/login') {
        $auth->login(Http::body());
    }
    if ($method === 'GET' && $path === '/auth/me') {
        Http::json(['ok' => true, 'user' => $auth->requireUser(), 'csrf_token' => $auth->csrfToken()]);
    }
    if ($method === 'POST' && $path === '/auth/logout') {
        $auth->requireCsrf();
        $auth->logout();
    }

    $user = $auth->requireUser();
    if (in_array($method, ['POST', 'PATCH', 'DELETE'], true)) {
        $auth->requireCsrf();
    }

    if ($method === 'GET' && $path === '/dashboard') {
        $stats = [
            'projects' => (int) $db->query("SELECT COUNT(*) FROM projects WHERE status <> 'archived'")->fetchColumn(),
            'active_projects' => (int) $db->query("SELECT COUNT(*) FROM projects WHERE status = 'active'")->fetchColumn(),
            'queued_jobs' => (int) $db->query("SELECT COUNT(*) FROM jobs WHERE status = 'queued'")->fetchColumn(),
            'running_jobs' => (int) $db->query("SELECT COUNT(*) FROM jobs WHERE status = 'running'")->fetchColumn(),
            'completed_jobs' => (int) $db->query("SELECT COUNT(*) FROM jobs WHERE status = 'success'")->fetchColumn(),
            'failed_jobs' => (int) $db->query("SELECT COUNT(*) FROM jobs WHERE status = 'failed'")->fetchColumn(),
        ];
        $recent = $db->query("SELECT j.id,j.job_type,j.status,j.format,j.created_at,j.github_run_url,p.name AS project_name
            FROM jobs j LEFT JOIN projects p ON p.id=j.project_id ORDER BY j.id DESC LIMIT 8")->fetchAll();
        Http::json(['ok' => true, 'stats' => $stats, 'recent_jobs' => $recent]);
    }

    $projects = new Projects($db);
    if ($method === 'GET' && $path === '/projects') {
        Http::json(['ok' => true, 'items' => $projects->all()]);
    }
    if ($method === 'POST' && $path === '/projects') {
        if (!in_array($user['role'], ['admin', 'editor'], true)) {
            Http::error('Недостаточно прав.', 403);
        }
        Http::json(['ok' => true, 'project' => $projects->create(Http::body(), (int) $user['id'])], 201);
    }

    if ($method === 'GET' && $path === '/jobs') {
        $stmt = $db->query("SELECT j.id,j.job_type,j.status,j.format,j.target_date,j.workflow_file,j.github_run_url,j.error_message,j.created_at,j.finished_at,p.name AS project_name
            FROM jobs j LEFT JOIN projects p ON p.id=j.project_id ORDER BY j.id DESC LIMIT 100");
        Http::json(['ok' => true, 'items' => $stmt->fetchAll()]);
    }

    if ($method === 'POST' && $path === '/jobs/generate') {
        if (!in_array($user['role'], ['admin', 'editor'], true)) {
            Http::error('Недостаточно прав.', 403);
        }
        $input = Http::body();
        $projectId = filter_var($input['project_id'] ?? null, FILTER_VALIDATE_INT);
        $format = (string) ($input['format'] ?? 'shorts');
        $date = trim((string) ($input['date'] ?? ''));
        if (!$projectId || !in_array($format, ['shorts', 'long_form', 'ad'], true)) {
            Http::error('Выберите проект и корректный формат.', 422);
        }
        if ($date !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            Http::error('Дата должна быть в формате YYYY-MM-DD.', 422);
        }
        $project = $projects->find((int) $projectId);
        if (!$project || $project['status'] !== 'active') {
            Http::error('Проект не найден или приостановлен.', 404);
        }

        $workflow = new GitHubActions();
        $job = $workflow->dispatchGenerate((int) $project['id'], (string) $project['slug'], $format, $date ?: null, (int) $user['id']);
        Http::json(['ok' => true, 'job' => $job], 202);
    }

    Http::error('Маршрут не найден.', 404);
} catch (Throwable $e) {
    error_log('[IFCF API] ' . $e->getMessage());
    Http::error('Внутренняя ошибка сервера.', 500);
}
