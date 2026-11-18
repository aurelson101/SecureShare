<?php
declare(strict_types=1);
// Test fixture only. Never configure this router in production.
if (getenv("APP_ENV") !== "test") {
    http_response_code(404);
    exit();
}
$path = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);
if (str_starts_with($path, "/assets/")) {
    return false;
}
$user = $_SERVER["HTTP_X_TEST_USER"] ?? "alice";
if ($user !== "none") {
    $_SERVER["HTTP_X_AUTH_REQUEST_USER"] = $user;
    $_SERVER["HTTP_X_AUTH_REQUEST_EMAIL"] = $user . "@example.test";
    $_SERVER["HTTP_X_AUTH_REQUEST_GROUPS"] = $_SERVER["HTTP_X_TEST_GROUPS"] ?? "";
}
require __DIR__ . "/../public/index.php";
