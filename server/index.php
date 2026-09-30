<?php
// If request is an API request (POST or Bearer Auth present), handle via api_handler.php
$headers = getallheaders();
$isApi = ($_SERVER['REQUEST_METHOD'] === 'POST') || 
         isset($headers['Authorization']) || 
         isset($headers['authorization']) || 
         isset($_SERVER['HTTP_AUTHORIZATION']) ||
         (isset($_GET['format']) && $_GET['format'] === 'json');

if ($isApi) {
    require_once __DIR__ . '/api_handler.php';
} else {
    // If opened in a browser, redirect or load the Incoming Payment Viewer
    header('Location: viewer.php');
    exit;
}
