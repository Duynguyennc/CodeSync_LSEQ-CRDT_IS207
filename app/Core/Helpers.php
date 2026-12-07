<?php
/**
 * Cac ham tro giup toan cuc (Escaping XSS, URL, dinh dang thoi gian, Base64Url)
 */

function e(?string $str): string
{
    return htmlspecialchars((string)$str, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function url(string $path = ''): string
{
    $clean = '/' . ltrim($path, '/');
    if ($clean === '/') {
        return (BASE_PATH === '' ? '/' : BASE_PATH . '/');
    }
    return BASE_PATH . $clean;
}

function asset(string $path): string
{
    return url('assets/' . ltrim($path, '/'));
}

function fullUrl(string $path = ''): string
{
    $clean = '/' . ltrim($path, '/');
    if ($clean === '/') {
        return APP_URL . '/';
    }
    return APP_URL . $clean;
}

function old(string $key, string $default = ''): string
{
    return isset($_SESSION['_old'][$key]) ? (string)$_SESSION['_old'][$key] : $default;
}

function setOldInput(array $data): void
{
    $_SESSION['_old'] = $data;
}

function clearOldInput(): void
{
    unset($_SESSION['_old']);
}

function formatDate(?string $datetime, string $format = 'd/m/Y H:i'): string
{
    if (empty($datetime)) {
        return '-';
    }
    try {
        $dt = new DateTime($datetime);
        return $dt->format($format);
    } catch (Exception $ex) {
        return $datetime;
    }
}

function base64UrlEncode(string $data): string
{
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function base64UrlDecode(string $data): string
{
    $remainder = strlen($data) % 4;
    if ($remainder) {
        $data .= str_repeat('=', 4 - $remainder);
    }
    $decoded = base64_decode(strtr($data, '-_', '+/'), true);
    return $decoded === false ? '' : $decoded;
}

function currentPath(): string
{
    $uri = $_SERVER['REQUEST_URI'] ?? '/';
    $path = parse_url($uri, PHP_URL_PATH) ?: '/';
    if (BASE_PATH !== '' && str_starts_with($path, BASE_PATH)) {
        $path = substr($path, strlen(BASE_PATH)) ?: '/';
    }
    return '/' . trim($path, '/');
}
