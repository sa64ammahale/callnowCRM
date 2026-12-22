<?php

function systemMailSetting(string $name, string $default = ''): string
{
    $value = getenv($name);
    return $value !== false && $value !== '' ? $value : (defined($name) ? (string)constant($name) : $default);
}

function sendSystemEmail(string $to, string $subject, string $bodyText): bool
{
    $host = trim(systemMailSetting('SMTP_HOST'));
    $username = trim(systemMailSetting('SMTP_USERNAME'));
    $password = systemMailSetting('SMTP_PASSWORD');
    $fromEmail = trim(systemMailSetting('SMTP_FROM_EMAIL', $username ?: (string)ini_get('sendmail_from')));
    if (!filter_var($to, FILTER_VALIDATE_EMAIL) || !filter_var($fromEmail, FILTER_VALIDATE_EMAIL)) {
        error_log('[Mailer] Missing or invalid sender or recipient email address.');
        return false;
    }

    $fromName = base64_encode(systemMailSetting('SMTP_FROM_NAME', 'CallNow CRM'));
    $subject = '=?UTF-8?B?' . base64_encode($subject) . '?=';
    $body = chunk_split(base64_encode($bodyText));
    $senderDomain = substr(strrchr($fromEmail, '@'), 1);
    $headers = [
        'From: =?UTF-8?B?' . $fromName . '?= <' . $fromEmail . '>',
        'Reply-To: ' . $fromEmail,
        'Date: ' . date('r'),
        'Message-ID: <' . bin2hex(random_bytes(16)) . '@' . $senderDomain . '>',
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=UTF-8',
        'Content-Transfer-Encoding: base64',
    ];

    if ($host === '' && $username === '' && $password === '') {
        $accepted = @mail($to, $subject, $body, implode("\r\n", $headers));
        if (!$accepted) {
            error_log('[Mailer] Local mail transport rejected the message. Configure SMTP if a relay is unavailable.');
        }
        return $accepted;
    }

    $port = filter_var(systemMailSetting('SMTP_PORT', '465'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
    $encryption = strtolower(trim(systemMailSetting('SMTP_ENCRYPTION', $port === 465 ? 'ssl' : 'tls')));
    if ($host === '' || !preg_match('/^[a-zA-Z0-9.-]+$/D', $host) || $username === '' || $password === ''
        || $port === false || !in_array($encryption, ['ssl', 'tls', 'starttls'], true) || !function_exists('curl_init')) {
        error_log('[Mailer] Invalid authenticated SMTP configuration or PHP cURL is unavailable.');
        return false;
    }

    $scheme = $encryption === 'ssl' ? 'smtps' : 'smtp';
    $headers[] = "To: <$to>";
    $headers[] = 'Subject: ' . $subject;
    $message = implode("\r\n", $headers) . "\r\n\r\n" . $body;
    $offset = 0;
    $curl = curl_init("$scheme://$host:$port");
    if ($curl === false) {
        error_log('[Mailer] Could not initialize SMTP transport.');
        return false;
    }
    try {
        $options = [
            CURLOPT_USERNAME => $username,
            CURLOPT_PASSWORD => $password,
            CURLOPT_USE_SSL => CURLUSESSL_ALL,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_MAIL_FROM => $fromEmail,
            CURLOPT_MAIL_RCPT => [$to],
            CURLOPT_UPLOAD => true,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_READFUNCTION => static function ($handle, $stream, int $length) use ($message, &$offset): string {
                $chunk = substr($message, $offset, $length);
                $offset += strlen($chunk);
                return $chunk;
            },
        ];
        $caFile = trim(systemMailSetting('SMTP_CA_FILE'));
        if ($caFile !== '') {
            $options[CURLOPT_CAINFO] = $caFile;
        }
        $configured = curl_setopt_array($curl, $options);
        if (!$configured || curl_exec($curl) === false) {
            $code = curl_errno($curl);
            $reply = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            error_log(sprintf('[Mailer] SMTP submission failed (cURL %d: %s, SMTP %d).', $code, curl_strerror($code), $reply));
            return false;
        }
        return true;
    } finally {
        curl_close($curl);
    }
}
