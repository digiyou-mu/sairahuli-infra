<?php
/**
 * Email sending: SMTP (recommended on Hostinger, using a mailbox on the site's domain)
 * with PHP mail() as a fallback. Supports one or more attachments.
 */
declare(strict_types=1);
defined('SRI') || exit;

/**
 * @param string[] $to
 * @param array<int,array{name:string,data:string,type:string}> $attachments
 * @return array{ok:bool,via:string,error:string}
 */
function send_mail(array $to, string $subject, string $text, string $html = '', array $attachments = [], string $replyTo = ''): array {
    $s = settings();
    $to = array_values(array_filter(array_map('trim', $to), fn($a) => filter_var($a, FILTER_VALIDATE_EMAIL)));
    if (!$to) return ['ok' => false, 'via' => 'none', 'error' => 'No valid recipient. Add one under Settings.'];

    $from = filter_var($s['from_email'], FILTER_VALIDATE_EMAIL) ? $s['from_email'] : 'no-reply@' . ($_SERVER['HTTP_HOST'] ?? 'localhost');
    if ($s['smtp_host'] !== '' && filter_var($s['smtp_user'], FILTER_VALIDATE_EMAIL)) $from = $s['smtp_user'];
    $fromName = preg_replace('/[\r\n"]/', '', (string)$s['from_name']) ?: 'Website';
    $subjectEnc = '=?UTF-8?B?' . base64_encode($subject) . '?=';

    $boundary = 'b' . bin2hex(random_bytes(12));
    $alt = 'a' . bin2hex(random_bytes(12));
    $headers = [
        'Date: ' . date('r'),
        'From: "' . $fromName . '" <' . $from . '>',
        'Message-ID: <' . bin2hex(random_bytes(10)) . '@' . substr(strrchr($from, '@'), 1) . '>',
        'MIME-Version: 1.0',
        'X-Mailer: SRI-Website',
    ];
    if ($replyTo !== '' && filter_var($replyTo, FILTER_VALIDATE_EMAIL)) $headers[] = 'Reply-To: ' . $replyTo;

    $altPart = "--$alt\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
             . chunk_split(base64_encode($text)) . "\r\n";
    if ($html !== '') {
        $altPart .= "--$alt\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
                  . chunk_split(base64_encode($html)) . "\r\n";
    }
    $altPart .= "--$alt--\r\n";

    if ($attachments) {
        $headers[] = "Content-Type: multipart/mixed; boundary=\"$boundary\"";
        $body = "--$boundary\r\nContent-Type: multipart/alternative; boundary=\"$alt\"\r\n\r\n$altPart\r\n";
        foreach ($attachments as $a) {
            $fn = preg_replace('/[^\w.\- ]/', '_', $a['name']);
            $body .= "--$boundary\r\nContent-Type: {$a['type']}; name=\"$fn\"\r\nContent-Transfer-Encoding: base64\r\n"
                   . "Content-Disposition: attachment; filename=\"$fn\"\r\n\r\n" . chunk_split(base64_encode($a['data'])) . "\r\n";
        }
        $body .= "--$boundary--\r\n";
    } else {
        $headers[] = "Content-Type: multipart/alternative; boundary=\"$alt\"";
        $body = $altPart;
    }

    if ($s['smtp_host'] !== '') {
        $r = smtp_send($to, $from, $subjectEnc, $headers, $body);
        if ($r === '') return ['ok' => true, 'via' => 'smtp', 'error' => ''];
        log_msg('mail', 'SMTP failed: ' . $r . ' — trying mail()');
        $err = $r;
    }
    $ok = @mail(implode(', ', $to), $subjectEnc, $body, implode("\r\n", $headers), '-f' . $from);
    if ($ok) return ['ok' => true, 'via' => 'mail', 'error' => ''];
    $msg = ($err ?? '') ?: 'PHP mail() returned false.';
    log_msg('mail', 'mail() failed: ' . $msg);
    return ['ok' => false, 'via' => 'mail', 'error' => $msg];
}

/** Minimal SMTP client (SSL on 465 or STARTTLS on 587, AUTH LOGIN). Returns '' on success or an error. */
function smtp_send(array $to, string $from, string $subjectEnc, array $headers, string $body): string {
    $s = settings();
    $host = (string)$s['smtp_host']; $port = (int)$s['smtp_port'] ?: 465;
    $secure = (string)$s['smtp_secure'];
    $remote = ($secure === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
    $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'SNI_enabled' => true]]);
    $fp = @stream_socket_client($remote, $errno, $errstr, 15, STREAM_CLIENT_CONNECT, $ctx);
    if (!$fp) return "Could not connect to $host:$port ($errstr)";
    stream_set_timeout($fp, 20);
    $read = function () use ($fp): string {
        $out = '';
        while (($line = fgets($fp, 1024)) !== false) { $out .= $line; if (strlen($line) < 4 || $line[3] === ' ') break; }
        return $out;
    };
    $cmd = function (string $c, array $okCodes) use ($fp, $read): string {
        if ($c !== '') fwrite($fp, $c . "\r\n");
        $r = $read();
        return in_array((int)substr($r, 0, 3), $okCodes, true) ? '' : trim($r ?: 'no reply') . ($c ? ' [' . strtok($c, ' ') . ']' : '');
    };
    $ehlo = 'EHLO ' . (preg_replace('/[^\w.-]/', '', $_SERVER['SERVER_NAME'] ?? 'localhost') ?: 'localhost');
    if ($e = $cmd('', [220])) { fclose($fp); return $e; }
    if ($e = $cmd($ehlo, [250])) { fclose($fp); return $e; }
    if ($secure === 'tls') {
        if ($e = $cmd('STARTTLS', [220])) { fclose($fp); return $e; }
        if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) { fclose($fp); return 'STARTTLS failed'; }
        if ($e = $cmd($ehlo, [250])) { fclose($fp); return $e; }
    }
    if ($s['smtp_user'] !== '') {
        if ($e = $cmd('AUTH LOGIN', [334])) { fclose($fp); return $e; }
        if ($e = $cmd(base64_encode((string)$s['smtp_user']), [334])) { fclose($fp); return $e; }
        if ($e = $cmd(base64_encode((string)$s['smtp_pass']), [235])) { fclose($fp); return 'Login rejected: ' . $e; }
    }
    if ($e = $cmd("MAIL FROM:<$from>", [250])) { fclose($fp); return $e; }
    foreach ($to as $rcpt) if ($e = $cmd("RCPT TO:<$rcpt>", [250, 251])) { fclose($fp); return $e; }
    if ($e = $cmd('DATA', [354])) { fclose($fp); return $e; }
    $msg = implode("\r\n", array_merge(['To: ' . implode(', ', $to), 'Subject: ' . $subjectEnc], $headers)) . "\r\n\r\n" . $body;
    $msg = preg_replace('/^\./m', '..', str_replace(["\r\n", "\n"], ["\n", "\r\n"], $msg));
    if ($e = $cmd($msg . "\r\n.", [250])) { fclose($fp); return $e; }
    $cmd('QUIT', [221]);
    fclose($fp);
    return '';
}
