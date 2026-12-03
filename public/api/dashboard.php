<?php
require dirname(__DIR__,2).'/app/bootstrap.php';require_login();
header('Content-Type: application/json; charset=utf-8');
$routers=$pdo->query("SELECT id,name,host,status,last_seen_at FROM routers ORDER BY name")->fetchAll();
echo json_encode(['ok'=>true,'live_adapter'=>false,'poll_seconds'=>5,'routers'=>$routers,'counts'=>[
 'routers'=>count($routers),'online'=>(int)$pdo->query("SELECT COUNT(*) FROM routers WHERE status='online'")->fetchColumn(),
 'offline'=>(int)$pdo->query("SELECT COUNT(*) FROM routers WHERE status='offline'")->fetchColumn()
]],JSON_UNESCAPED_SLASHES);
