
<?php

function jsonResponse($data, int $statusCode = 200): void
{
    http_response_code($statusCode);

    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');

    echo json_encode(
        $data,
        JSON_UNESCAPED_UNICODE |
        JSON_PRETTY_PRINT |
        JSON_INVALID_UTF8_SUBSTITUTE
    );

    exit;
}

function successResponse(
    $data = null,
    string $message = 'Запрос выполнен успешно',
    int $statusCode = 200
): void
{
    jsonResponse([
        'success' => true,
        'message' => $message,
        'data' => $data
    ], $statusCode);
}

function errorResponse(
    string $message,
    int $statusCode = 400
): void
{
    jsonResponse([
        'success' => false,
        'message' => $message,
        'data' => null
    ], $statusCode);
}

function requireMethod(string $method): void
{
    if ($_SERVER['REQUEST_METHOD'] !== $method) {
        header('Allow: ' . $method);

        errorResponse(
            'Метод запроса не поддерживается',
            405
        );
    }
}

function getJsonInput(): array
{
    $input = file_get_contents('php://input');
    $data = json_decode($input);

    if (json_last_error() !== JSON_ERROR_NONE ||
        !($data instanceof stdClass)) {
        errorResponse('Некорректный формат JSON', 400);
    }

    return (array) $data;
}
