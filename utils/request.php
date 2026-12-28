<?php

function getSessionId(): ?string
{
    // Cookies (new and legacy)
    if (!empty($_COOKIE['sid'])) {
        return trim((string)$_COOKIE['sid']);
    }
    if (!empty($_COOKIE['session_id'])) { // legacy
        return trim((string)$_COOKIE['session_id']);
    }

    // Headers (normalized by PHP into $_SERVER)
    if (!empty($_SERVER['HTTP_X_SESSION_ID'])) {
        return trim((string)$_SERVER['HTTP_X_SESSION_ID']);
    }
    if (!empty($_SERVER['HTTP_SESSION_ID'])) { // legacy header
        return trim((string)$_SERVER['HTTP_SESSION_ID']);
    }

    return null;
}

/** Les anciens identifiants transmis par en-tête ne peuvent pas créer de cookie. */
function getActivitySessionId(array $server, array $cookies): ?string
{
    $type = trim(explode(';', $server['CONTENT_TYPE'] ?? '', 2)[0]);
    if (strcasecmp($type, 'application/json') !== 0 || !in_array($server['HTTP_ORIGIN'] ?? '', [
        'https://shinederu.ch',
        'https://box.shinederu.ch',
        'https://wake.shinederu.ch',
        'https://melodyquest.shinederu.ch',
        'https://test-melodyquest.shinederu.ch',
    ], true)) {
        return null;
    }

    $sid = $cookies['sid'] ?? null;
    return is_string($sid) && preg_match('/\A[a-f0-9]{64}\z/', $sid) ? $sid : null;
}
