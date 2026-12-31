<?php
// Endpoint fournissant un jeton CSRF au formulaire de contact statique.

require_once __DIR__ . '/includes/csrf.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode([
        'success' => false,
        'errors' => ['Méthode non autorisée.']
    ]);
    exit;
}

echo json_encode([
    'success' => true,
    'csrf_token' => csrf_token()
]);
