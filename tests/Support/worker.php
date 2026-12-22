<?php

// What a web server runs for each request in WorkersTest: a new client, and one call.

declare(strict_types=1);

use LexQ\Client;
use LexQ\LexqException;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$client = new Client('lexq-test-key', (string) getenv('LEXQ_BASE_URL'), retries: false, breakerCooldownMs: 300);
$result = $client->execute('g', [], static fn(LexqException $error): string => $error->reason->value);
echo json_encode([$result->value ?? 'decision', getmypid()]);
