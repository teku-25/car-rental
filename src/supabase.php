<?php
declare(strict_types=1);

function supabaseRequest(string $table, string $method = 'GET', array $query = [], ?array $body = null, bool $single = false): array
{
    $base = rtrim((string) getenv('SUPABASE_URL'), '/');
    $key = (string) getenv('SUPABASE_SECRET_KEY');
    if ($base === '' || $key === '' || !function_exists('curl_init')) {
        throw new RuntimeException('Supabase is not configured. Set SUPABASE_URL and SUPABASE_SECRET_KEY in .env and enable PHP cURL.');
    }

    $url = $base . '/rest/v1/' . rawurlencode('rental_' . $table);
    if ($query) {
        $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }
    $headers = [
        'apikey: ' . $key,
        'Authorization: Bearer ' . $key,
        'Accept: application/json',
    ];
    if ($body !== null) {
        $headers[] = 'Content-Type: application/json';
        $headers[] = 'Prefer: return=representation';
    }
    if ($single) {
        $headers[] = 'Accept: application/vnd.pgrst.object+json';
    }

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_POSTFIELDS => $body === null ? null : json_encode($body, JSON_THROW_ON_ERROR),
    ]);
    $raw = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $error = curl_error($ch);
    curl_close($ch);
    if ($raw === false) {
        throw new RuntimeException('Could not connect to Supabase: ' . $error);
    }
    $data = $raw === '' ? null : json_decode($raw, true);
    if ($status < 200 || $status >= 300) {
        $message = is_array($data) ? ($data['message'] ?? $data['hint'] ?? $data['error'] ?? 'Request failed') : 'Request failed';
        throw new RuntimeException('Supabase error: ' . $message);
    }
    return is_array($data) ? $data : [];
}

function dbList(string $table, array $query = []): array
{
    return supabaseRequest($table, 'GET', $query + ['select' => '*']);
}

function dbInsert(string $table, array $data): array
{
    return supabaseRequest($table, 'POST', [], $data);
}

function dbUpdate(string $table, array $where, array $data): array
{
    return supabaseRequest($table, 'PATCH', $where, $data);
}

function dbDelete(string $table, array $where): array
{
    return supabaseRequest($table, 'DELETE', $where);
}

