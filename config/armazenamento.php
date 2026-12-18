<?php
declare(strict_types=1);

function storage_supabase_configurado(): bool
{
    return (getenv('SUPABASE_URL') ?: '') !== ''
        && (getenv('SUPABASE_SERVICE_ROLE_KEY') ?: '') !== ''
        && (getenv('SUPABASE_STORAGE_BUCKET') ?: '') !== '';
}

function storage_supabase_upload(string $arquivoTemporario, string $caminho, string $mime): string
{
    $base = rtrim((string) getenv('SUPABASE_URL'), '/');
    $bucket = rawurlencode((string) getenv('SUPABASE_STORAGE_BUCKET'));
    $objeto = implode('/', array_map('rawurlencode', explode('/', ltrim($caminho, '/'))));
    $url = "{$base}/storage/v1/object/{$bucket}/{$objeto}";
    $conteudo = file_get_contents($arquivoTemporario);
    if ($conteudo === false) {
        throw new RuntimeException('Não foi possível ler a imagem para o armazenamento.');
    }
    $headers = [
        'Authorization: Bearer ' . getenv('SUPABASE_SERVICE_ROLE_KEY'),
        'apikey: ' . getenv('SUPABASE_SERVICE_ROLE_KEY'),
        'Content-Type: ' . $mime,
        'x-upsert: false',
    ];
    $contexto = stream_context_create(['http' => [
        'method' => 'POST',
        'header' => implode("\r\n", $headers),
        'content' => $conteudo,
        'ignore_errors' => true,
        'timeout' => 30,
    ]]);
    $resposta = file_get_contents($url, false, $contexto);
    $status = (int) (($http_response_header[0] ?? '') ? preg_replace('/^HTTP\/\S+\s+(\d+).*$/', '$1', $http_response_header[0]) : 0);
    if ($resposta === false || $status < 200 || $status >= 300) {
        throw new RuntimeException('Não foi possível armazenar a imagem no Supabase Storage.');
    }
    return $base . '/storage/v1/object/public/' . rawurlencode((string) getenv('SUPABASE_STORAGE_BUCKET')) . '/' . $objeto;
}

function storage_supabase_delete_url(string $url): void
{
    $base = rtrim((string) getenv('SUPABASE_URL'), '/');
    $prefix = $base . '/storage/v1/object/public/';
    if (strncmp($url, $prefix, strlen($prefix)) !== 0) return;
    $relativo = substr($url, strlen($prefix));
    $partes = explode('/', $relativo, 2);
    if (count($partes) !== 2) return;
    $bucket = rawurlencode($partes[0]);
    $objeto = implode('/', array_map('rawurlencode', explode('/', $partes[1])));
    $contexto = stream_context_create(['http' => [
        'method' => 'DELETE',
        'header' => implode("\r\n", [
            'Authorization: Bearer ' . getenv('SUPABASE_SERVICE_ROLE_KEY'),
            'apikey: ' . getenv('SUPABASE_SERVICE_ROLE_KEY'),
        ]),
        'ignore_errors' => true,
        'timeout' => 30,
    ]]);
    @file_get_contents("{$base}/storage/v1/object/{$bucket}/{$objeto}", false, $contexto);
}
