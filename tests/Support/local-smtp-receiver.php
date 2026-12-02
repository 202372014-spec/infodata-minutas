<?php

// Receptor de pruebas de un solo mensaje. Escucha exclusivamente en loopback.
$server = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
if ($server === false) {
    fwrite(STDERR, "No se pudo iniciar el receptor SMTP local: {$errorMessage}\n");
    exit(1);
}

$address = stream_socket_get_name($server, false);
fwrite(STDOUT, substr(strrchr($address, ':'), 1)."\n");
fflush(STDOUT);

$client = stream_socket_accept($server, 10);
if ($client === false) {
    exit(1);
}

stream_set_timeout($client, 6);
fwrite($client, "220 smtp.example.test ESMTP\r\n");
$reject = ($argv[1] ?? null) === 'reject';
$recipients = [];
$message = null;
$responseCode = null;

while (($line = fgets($client)) !== false) {
    $command = rtrim($line, "\r\n");

    if ($message !== null) {
        if ($command === '.') {
            $responseCode = 250;
            fwrite($client, "250 2.0.0 Aceptado por el receptor de pruebas\r\n");
            break;
        }

        $message .= str_starts_with($line, '..') ? substr($line, 1) : $line;
        continue;
    }

    if (preg_match('/^(EHLO|HELO|MAIL FROM:|RSET)/i', $command)) {
        fwrite($client, "250 smtp.example.test\r\n");
    } elseif (preg_match('/^RCPT TO:<([^>]+)>/i', $command, $matches)) {
        $recipients[] = $matches[1];
        if ($reject) {
            $responseCode = 550;
            fwrite($client, "550 5.1.1 Destinatario rechazado por la prueba\r\n");
            break;
        }
        fwrite($client, "250 2.1.5 Destinatario aceptado\r\n");
    } elseif ($command === 'DATA') {
        $message = '';
        fwrite($client, "354 Termina con un punto en una línea independiente\r\n");
    } else {
        fwrite($client, "500 Comando no soportado\r\n");
    }
}

fclose($client);
fclose($server);
$capture = json_encode([
    'code' => $responseCode,
    'recipients' => $recipients,
    'message' => $message,
], JSON_THROW_ON_ERROR);

if (file_put_contents($argv[2], $capture) === false) {
    exit(1);
}

fwrite(STDOUT, "captured\n");
