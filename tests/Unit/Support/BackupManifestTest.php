<?php

use App\Support\Database\BackupManifest;

test('a manifest is named after the whole file it describes', function () {
    expect(BackupManifest::pathFor('/data/backups/database/videtrack-20261130-030000.sqlite.gz'))
        ->toBe('/data/backups/database/videtrack-20261130-030000.sqlite.gz.manifest.json')
        ->and(BackupManifest::pathFor('videtrack-20261130-030000.sqlite'))->toBe('videtrack-20261130-030000.sqlite.manifest.json');
});
