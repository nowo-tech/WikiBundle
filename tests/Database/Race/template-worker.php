<?php

declare(strict_types=1);

/*
 * 2.19 worker: the other request of a template race. Inserts a template row of <space id> at <slot> (with <purpose>,
 * or none for `-`) in an open transaction, prints `ready`, holds it for <hold> seconds, then commits and prints
 * `committed`.
 *
 * Usage: php template-worker.php <space id> <slot> <purpose|-> <hold seconds>
 */

use Nowo\WikiBundle\Tests\Support\WikiTestDatabase;
use Nowo\WikiBundle\ValueObject\Uuid;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

[, $spaceId, $slot, $purpose, $hold] = $argv;

$connection = WikiTestDatabase::connect()->getConnection();
$connection->beginTransaction();
$connection->insert('wiki_page_templates', [
    'id'            => Uuid::generate()->toString(),
    'space_id'      => $spaceId,
    'slot'          => (int) $slot,
    'purpose'       => $purpose === '-' ? null : $purpose,
    'title'         => 'Other request',
    'body_markdown' => '',
    'created_at'    => '2027-01-02 09:00:00',
    'updated_at'    => '2027-01-02 09:00:00',
    'version'       => 1,
]);
echo "ready\n";
fflush(\STDOUT);
usleep((int) ((float) $hold * 1_000_000));
$connection->commit();
echo "committed\n";
