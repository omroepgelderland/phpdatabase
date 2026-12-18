<?php

declare(strict_types=1);

namespace OmroepGelderland\Database\Tests\PHPStan;

use OmroepGelderland\Database\Database;

use function PHPStan\Testing\assertType;

/**
 * Verifies the return types inferred by PHPStan for the database methods.
 *
 * This function is intentionally never called at runtime. PHPStan analyses
 * its body and reports an error if an inferred type differs from the
 * expected type specified in an assertType() call.
 */
function checkInference(Database $db): void
{
    assertType('string|null', $db->selectSingle('SELECT 1'));
    assertType('array<string, string|null>', $db->selectRow('SELECT 1 AS id'));
    assertType('array<string, string|null>|null', $db->selectRowOrNull('SELECT 1 AS id'));
    assertType('list<array<string, string|null>>', $db->selectRows('SELECT 1 AS id'));
    assertType('list<string|null>', $db->selectColumn('SELECT id FROM users'));
    assertType('list<int|null>', $db->selectColumn(
        'SELECT parent_id FROM articles',
        mapper: static fn (?string $id): ?int => $id === null ? null : (int)$id,
    ));
    assertType('list<int>', $db->selectColumn('SELECT id FROM users', mapper: \intval(...)));
    assertType('list<stdClass>', $db->selectMapped('SELECT * FROM users', [], static fn (array $row): \stdClass => (object)$row));
    assertType('int<1, 10>', $db->transaction(static fn (Database $db): int => random_int(1, 10)));
    assertType('Generator<int, string|null, mixed, mixed>', $db->iterateColumn('SELECT id FROM users'));
    assertType('Generator<int, int, mixed, mixed>', $db->iterateColumn('SELECT id FROM users', mapper: \intval(...)));
    assertType('int', $db->execute('DELETE FROM examples'));
    assertType('int', $db->executeMultiple('DELETE FROM examples WHERE id = ?', [[1], [2]]));
    assertType('int', $db->update('examples', ['label' => 'new'], ['id' => 1]));
    assertType('int', $db->delete('examples', ['id' => 1]));
    assertType('int|string|null', $db->insert('examples', ['label' => 'new']));
    assertType('list<int|string|null>', $db->insertMultiple('examples', [['label' => 'new']]));
    $result = $db->upsert('examples', ['id' => 1, 'label' => 'new'], ['label']);
    assertType("'insert'|'update'", $result['action']);
    if ($result['action'] === 'insert') {
        assertType('int|string|null', $result['id']);
    } else {
        assertType('bool', $result['updated']);
    }
}
