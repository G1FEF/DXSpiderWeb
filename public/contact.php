<?php

declare(strict_types=1);

ini_set('display_errors', '0');
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function contactResponse(int $code, array $data): never
{
    http_response_code($code);
    echo json_encode($data, JSON_THROW_ON_ERROR);
    exit;
}

function contactSettings(): array
{
    $file = realpath((getenv('DXSPIDER_STATE_DIRECTORY', true) ?: dirname(__DIR__) . '/.dxspider-state')
        . '/contact-config.php');
    $web = realpath(__DIR__);
    if ($file === false || $web === false || str_starts_with($file, $web . DIRECTORY_SEPARATOR)) {
        throw new RuntimeException('The private contact configuration is missing or under the web root.');
    }
    $settings = require $file;
    foreach (['to', 'from'] as $key) {
        $address = $settings[$key] ?? null;
        if (!is_string($address) || !filter_var($address, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('Configure a valid contact mail recipient and sender.');
        }
    }
    return $settings;
}

function contactText(string $key, int $maxBytes): ?string
{
    $field = $_POST[$key] ?? null;
    if (!is_string($field) || strlen($field) > $maxBytes || !preg_match('//u', $field)) {
        return null;
    }
    $field = trim($field);
    return $field === '' ? null : $field;
}

$method = $_SERVER['REQUEST_METHOD'] ?? '';
if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    contactResponse(405, ['status' => 'unavailable']);
}

// Discard trapped submissions before opening a session or sending mail.
if ($method === 'POST' && ($_POST['telephone'] ?? '') !== '') {
    contactResponse(200, ['status' => 'sent']);
}

try {
    $settings = contactSettings();
    session_name('dxspider_contact');
    session_set_cookie_params([
        'path' => $_SERVER['SCRIPT_NAME'] ?? '/contact.php',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
    if (!session_start(['use_strict_mode' => 1, 'use_only_cookies' => 1])) {
        throw new RuntimeException('Could not start the contact session.');
    }

    $now = time();
    $challenges = array_filter($_SESSION['challenges'] ?? [], static fn (array $entry): bool => $entry['expires'] > $now);
    if ($method === 'GET') {
        $left = random_int(1, 9);
        $right = random_int(1, 9);
        $token = bin2hex(random_bytes(16));
        $challenges[$token] = ['answer' => $left + $right, 'expires' => $now + 900];
        $_SESSION['challenges'] = array_slice($challenges, -8, null, true);
        session_write_close();
        contactResponse(200, ['challenge' => $token, 'left' => $left, 'right' => $right]);
    }

    $token = $_POST['challenge'] ?? '';
    $challenge = is_string($token) ? ($challenges[$token] ?? null) : null;
    if ($challenge !== null) {
        unset($challenges[$token]);
    }
    $_SESSION['challenges'] = $challenges;
    session_write_close();

    $answer = $_POST['answer'] ?? '';
    if ($challenge === null || !is_string($answer) || !preg_match('/\A[0-9]{1,2}\z/', $answer)
        || (int) $answer !== $challenge['answer']) {
        contactResponse(422, ['status' => 'verify']);
    }

    $name = contactText('name', 480);
    $email = contactText('email', 254);
    $subject = contactText('subject', 640);
    $message = contactText('message', 20000);
    if ($name === null || $email === null || $subject === null || $message === null
        || !filter_var($email, FILTER_VALIDATE_EMAIL)
        || preg_match('/[\x00-\x1f\x7f]/', $name . $subject)
        || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $message)) {
        contactResponse(422, ['status' => 'invalid']);
    }

    $body = "Name: $name\nContact email: $email\nSubject: $subject\n\n$message";
    $body = str_replace(["\r\n", "\r"], "\n", $body);
    $body = str_replace("\n", "\r\n", $body);
    if (!mail($settings['to'], 'DXSpider website contact form', chunk_split(base64_encode($body)), [
        'From' => $settings['from'],
        'Reply-To' => $email,
        'MIME-Version' => '1.0',
        'Content-Type' => 'text/plain; charset=UTF-8',
        'Content-Transfer-Encoding' => 'base64',
    ])) {
        throw new RuntimeException('The server mail transport did not accept the contact message.');
    }
} catch (Throwable $error) {
    error_log('DXSpider contact form: ' . $error->getMessage());
    contactResponse(503, ['status' => 'unavailable']);
}

contactResponse(200, ['status' => 'sent']);
