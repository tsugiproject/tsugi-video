<?php
declare(strict_types=1);

// Idempotent upgrades shown on the Migrate page. Each step decides what to do
// by looking at the database. Historical ownership is resolved here and nowhere else.

/**
 * @return list<array{id: string, title: string, explain: string}>
 */
function migrate_catalog(): array
{
    return [
        [
            'id' => 'owner-column',
            'title' => 'Add the owner column',
            'explain' => 'Adds jobs.owner_collection when this database was created before ownership. The column may be empty until the later steps finish. A new installation already has it.',
        ],
        [
            'id' => 'owner-assign',
            'title' => 'Assign unambiguous owners',
            'explain' => 'Gives a video an owner only when its source path and its placements name a single collection. An owner that is already set is left as it is. Anything unclear is left for the next step. This step waits until the collections folder can be read, so a missing volume cannot hide a source path. It can be run again after the folder is mounted.',
        ],
        [
            'id' => 'owner-resolve',
            'title' => 'Resolve remaining videos',
            'explain' => 'Choose a collection for each video that is still unowned. This does not change a video that already has an owner.',
        ],
        [
            'id' => 'owner-required',
            'title' => 'Require an owner',
            'explain' => 'Makes owner_collection required once every video has an owner. That check runs again immediately before the table is changed.',
        ],
    ];
}

function migrate_state_label(string $state): string
{
    return match ($state) {
        'complete' => 'Done',
        'ready' => 'Ready',
        default => 'Waiting',
    };
}

/**
 * @return array{state: string, summary: string, rows: list<array{id: string, title: string, source: string, placements: string, decision: string, reason: string}>, collections: list<string>, warning: bool}
 */
function migrate_status(string $id): array
{
    try {
        return match ($id) {
            'owner-column' => migrate_status_owner_column(),
            'owner-assign' => migrate_status_owner_assign(),
            'owner-resolve' => migrate_status_owner_resolve(),
            'owner-required' => migrate_status_owner_required(),
            default => migrate_result('blocked', 'Unknown migration.'),
        };
    } catch (Throwable $error) {
        return migrate_result('blocked', $error->getMessage());
    }
}

function migrate_apply(string $id): string
{
    return match ($id) {
        'owner-column' => migrate_apply_owner_column(),
        'owner-assign' => migrate_apply_owner_assign(),
        'owner-required' => migrate_apply_owner_required(),
        default => throw new InvalidArgumentException('Unknown migration.'),
    };
}

/**
 * One collection, or null when the source path and the placements do not agree.
 *
 * @param list<string> $placements
 * @param array<string, string> $known lowercase slug => stored spelling
 * @return array{owner: ?string, reason: string}
 */
function migrate_owner_decision(?string $source, array $placements, array $known): array
{
    $knownHits = [];
    $unknown = [];
    $names = [];
    if ($source !== null && $source !== '') {
        $names[] = $source;
    }
    foreach ($placements as $slug) {
        if ($slug !== '') {
            $names[] = $slug;
        }
    }
    foreach ($names as $slug) {
        $canonical = $known[strtolower($slug)] ?? null;
        if ($canonical === null) {
            $unknown[strtolower($slug)] = $slug;
            continue;
        }
        $knownHits[strtolower($canonical)] = $canonical;
    }
    $knownList = array_values($knownHits);
    $unknownList = array_values($unknown);
    if (count($knownList) === 1 && $unknownList === []) {
        return [
            'owner' => $knownList[0],
            'reason' => 'Only ' . $knownList[0] . ' is named by the source file and the placements.',
        ];
    }
    if ($knownList === [] && $unknownList === []) {
        return [
            'owner' => null,
            'reason' => 'The source file and the placements do not name a collection.',
        ];
    }
    if ($unknownList !== []) {
        $listed = implode(', ', $unknownList);
        $reason = count($unknownList) === 1
            ? 'Left unassigned because ' . $listed . ' is not a collection on this server.'
            : 'Left unassigned because ' . $listed . ' are not collections on this server.';
        return [
            'owner' => null,
            'reason' => $reason,
        ];
    }
    return [
        'owner' => null,
        'reason' => 'Left unassigned because more than one collection is associated with this video: ' . implode(', ', $knownList) . '.',
    ];
}

/**
 * @param list<array{id: string, title: string, source: string, placements: string, decision: string, reason: string}> $rows
 * @param list<string> $collections
 * @return array{state: string, summary: string, rows: list<array{id: string, title: string, source: string, placements: string, decision: string, reason: string}>, collections: list<string>, warning: bool}
 */
function migrate_result(string $state, string $summary, array $rows = [], array $collections = [], bool $warning = false): array
{
    return [
        'state' => $state,
        'summary' => $summary,
        'rows' => $rows,
        'collections' => $collections,
        'warning' => $warning,
    ];
}

function migrate_has_table(string $table): bool
{
    if (!preg_match('/^[A-Za-z0-9_]+$/', $table)) {
        return false;
    }
    $statement = db()->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?');
    $statement->execute([$table]);
    $count = $statement->fetchColumn();
    return is_numeric($count) && (int) $count > 0;
}

/**
 * @return array{nullable: bool}|null
 */
function migrate_owner_column(): ?array
{
    if (!migrate_has_table('jobs')) {
        return null;
    }
    $rows = db()->query('SHOW COLUMNS FROM jobs')->fetchAll();
    foreach ($rows as $row) {
        if (!is_array($row) || ($row['Field'] ?? '') !== 'owner_collection') {
            continue;
        }
        return ['nullable' => strtoupper((string) ($row['Null'] ?? '')) === 'YES'];
    }
    return null;
}

/**
 * @return array{state: string, summary: string, rows: list<array{id: string, title: string, source: string, placements: string, decision: string, reason: string}>, collections: list<string>, warning: bool}
 */
function migrate_status_owner_column(): array
{
    if (!migrate_has_table('jobs')) {
        return migrate_result('blocked', 'The jobs table is not in this database yet. Finish installation, then open this page again.');
    }
    $column = migrate_owner_column();
    if ($column === null) {
        return migrate_result('ready', 'jobs.owner_collection is not in this database.');
    }
    $note = $column['nullable']
        ? 'It can still be empty.'
        : 'It already requires a value.';
    return migrate_result('complete', 'The owner column is present. ' . $note);
}

function migrate_apply_owner_column(): string
{
    $status = migrate_status_owner_column();
    if ($status['state'] === 'blocked') {
        throw new RuntimeException($status['summary']);
    }
    if ($status['state'] === 'complete') {
        return 'The owner column is already present.';
    }
    try {
        db()->exec('ALTER TABLE jobs ADD COLUMN owner_collection VARCHAR(64) NULL');
    } catch (PDOException $error) {
        if (migrate_owner_column() !== null) {
            return 'The owner column is already present.';
        }
        throw new RuntimeException('Could not add the owner column. ' . $error->getMessage(), 0, $error);
    }
    return 'Added jobs.owner_collection. It can be empty until every video has an owner.';
}

/**
 * @return array{known: array<string, string>, list: list<string>}
 */
function migrate_known_collections(): array
{
    if (!migrate_has_table('collections')) {
        throw new RuntimeException('The collections table is not in this database.');
    }
    $rows = db()->query('SELECT slug FROM collections ORDER BY slug')->fetchAll();
    $known = [];
    $list = [];
    foreach ($rows as $row) {
        if (!is_array($row) || !is_string($row['slug'] ?? null) || $row['slug'] === '') {
            continue;
        }
        $known[strtolower($row['slug'])] = $row['slug'];
        $list[] = $row['slug'];
    }
    return ['known' => $known, 'list' => $list];
}

// Null when the folder can be listed. Otherwise a warning, and automatic assignment must not run.
function migrate_folder_error(string $path): ?string
{
    $path = rtrim($path, '/');
    if ($path === '') {
        return 'The collections folder is not configured. Automatic ownership assignment is paused until it can be read.';
    }
    $real = realpath($path);
    if ($real === false || !is_dir($real) || !is_readable($real)) {
        return 'The collections folder is not available (' . $path . '). Automatic ownership assignment is paused until that folder can be read.';
    }
    $handle = opendir($real);
    if ($handle === false) {
        return 'The collections folder could not be read (' . $real . '). Automatic ownership assignment is paused until that folder can be read.';
    }
    closedir($handle);
    return null;
}

function migrate_collections_root_error(): ?string
{
    return migrate_folder_error(collections_root());
}

function migrate_source_slug(string $path): ?string
{
    $path = str_replace('\\', '/', $path);
    if ($path === '' || str_contains($path, "\0")) {
        return null;
    }
    $root = realpath(collections_root());
    if ($root === false) {
        return null;
    }
    $root = str_replace('\\', '/', $root);
    if (!str_starts_with($path, $root . '/')) {
        return null;
    }
    $rest = substr($path, strlen($root) + 1);
    if ($rest === '' || str_contains($rest, '/../') || str_starts_with($rest, '../')) {
        return null;
    }
    $slug = explode('/', $rest, 2)[0];
    if ($slug === '' || $slug === '.' || $slug === '..') {
        return null;
    }
    return $slug;
}

/**
 * @return list<array{id: string, title: string, source: string, placements: string, decision: string, reason: string}>
 */
function migrate_unowned_rows(): array
{
    if (migrate_owner_column() === null) {
        throw new RuntimeException('Add the owner column first.');
    }
    if (!migrate_has_table('placements')) {
        throw new RuntimeException('The placements table is not in this database.');
    }
    $known = migrate_known_collections()['known'];
    $jobs = db()->query("SELECT id, title, source_path FROM jobs WHERE owner_collection IS NULL OR TRIM(owner_collection) = '' ORDER BY title, id")->fetchAll();
    $places = db()->query('SELECT job_id, collection, logical_key FROM placements ORDER BY collection, logical_key')->fetchAll();
    $byJob = [];
    foreach ($places as $place) {
        if (!is_array($place) || !is_string($place['job_id'] ?? null) || !is_string($place['collection'] ?? null)) {
            continue;
        }
        $key = is_string($place['logical_key'] ?? null) ? $place['logical_key'] : '';
        $byJob[$place['job_id']][] = ['collection' => $place['collection'], 'key' => $key];
    }
    $rows = [];
    foreach ($jobs as $job) {
        if (!is_array($job) || !is_string($job['id'] ?? null)) {
            continue;
        }
        $id = $job['id'];
        $source = is_string($job['source_path'] ?? null) ? $job['source_path'] : '';
        $jobPlaces = $byJob[$id] ?? [];
        $slugs = [];
        $labels = [];
        foreach ($jobPlaces as $place) {
            $slugs[] = $place['collection'];
            $labels[] = $place['key'] === '' ? $place['collection'] : $place['collection'] . ' / ' . $place['key'];
        }
        $decision = migrate_owner_decision(migrate_source_slug($source), $slugs, $known);
        $title = is_string($job['title'] ?? null) ? trim($job['title']) : '';
        $rows[] = [
            'id' => $id,
            'title' => $title === '' ? $id : $title,
            'source' => $source === '' ? '—' : $source,
            'placements' => $labels === [] ? '—' : implode(', ', $labels),
            'decision' => $decision['owner'] ?? '',
            'reason' => $decision['reason'],
        ];
    }
    return $rows;
}

function migrate_unowned_count(): int
{
    $count = db()->query("SELECT COUNT(*) FROM jobs WHERE owner_collection IS NULL OR TRIM(owner_collection) = ''")->fetchColumn();
    return is_numeric($count) ? (int) $count : 0;
}

/**
 * @param list<array{id: string, title: string, source: string, placements: string, decision: string, reason: string}> $rows
 * @return array{0: list<array{id: string, title: string, source: string, placements: string, decision: string, reason: string}>, 1: list<array{id: string, title: string, source: string, placements: string, decision: string, reason: string}>}
 */
function migrate_split_rows(array $rows): array
{
    $assign = [];
    $hold = [];
    foreach ($rows as $row) {
        if ($row['decision'] !== '') {
            $assign[] = $row;
        } else {
            $hold[] = $row;
        }
    }
    return [$assign, $hold];
}

/**
 * @return array{state: string, summary: string, rows: list<array{id: string, title: string, source: string, placements: string, decision: string, reason: string}>, collections: list<string>, warning: bool}
 */
function migrate_status_owner_assign(): array
{
    $column = migrate_status_owner_column();
    if ($column['state'] !== 'complete') {
        return migrate_result('blocked', 'Add the owner column first.');
    }
    $rootError = migrate_collections_root_error();
    if ($rootError !== null && migrate_unowned_count() > 0) {
        return migrate_result('blocked', $rootError, [], [], true);
    }
    $rows = migrate_unowned_rows();
    [$assign, $hold] = migrate_split_rows($rows);
    if ($assign === []) {
        if ($hold === []) {
            return migrate_result('complete', 'Every video that can be recognized from its source file and placements already has an owner.');
        }
        $count = count($hold);
        return migrate_result('complete', $count . ($count === 1 ? ' video still needs' : ' videos still need') . ' a collection chosen by hand. Nothing left can be assigned automatically.');
    }
    $count = count($assign);
    $left = count($hold);
    $summary = $count . ($count === 1 ? ' video has' : ' videos have') . ' one clear owner.';
    if ($left > 0) {
        $summary .= ' ' . $left . ($left === 1 ? ' video is' : ' videos are') . ' left for the next step.';
    }
    return migrate_result('ready', $summary, $rows);
}

function migrate_apply_owner_assign(): string
{
    $rootError = migrate_collections_root_error();
    if ($rootError !== null && migrate_unowned_count() > 0) {
        throw new RuntimeException($rootError);
    }
    $status = migrate_status_owner_assign();
    if ($status['state'] === 'blocked') {
        throw new RuntimeException($status['summary']);
    }
    if ($status['state'] === 'complete') {
        return $status['summary'];
    }
    $rows = migrate_unowned_rows();
    $assigned = 0;
    $unchanged = 0;
    db_atomic(function () use ($rows, &$assigned, &$unchanged): void {
        $statement = db()->prepare("UPDATE jobs SET owner_collection=?, updated_at=CURRENT_TIMESTAMP WHERE id=? AND (owner_collection IS NULL OR TRIM(owner_collection) = '')");
        foreach ($rows as $row) {
            if ($row['decision'] === '') {
                continue;
            }
            $statement->execute([$row['decision'], $row['id']]);
            if ($statement->rowCount() === 1) {
                $assigned++;
            } else {
                $unchanged++;
            }
        }
    });
    $message = 'Assigned ' . $assigned . ($assigned === 1 ? ' owner.' : ' owners.');
    if ($unchanged > 0) {
        $message .= ' ' . $unchanged . ' already had an owner and ' . ($unchanged === 1 ? 'was' : 'were') . ' left unchanged.';
    }
    return $message;
}

/**
 * @return array{state: string, summary: string, rows: list<array{id: string, title: string, source: string, placements: string, decision: string, reason: string}>, collections: list<string>, warning: bool}
 */
function migrate_status_owner_resolve(): array
{
    $column = migrate_status_owner_column();
    if ($column['state'] !== 'complete') {
        return migrate_result('blocked', 'Add the owner column first.');
    }
    $rootError = migrate_collections_root_error();
    if ($rootError === null) {
        $assign = migrate_status_owner_assign();
        if ($assign['state'] === 'blocked') {
            return migrate_result('blocked', $assign['summary']);
        }
        if ($assign['state'] === 'ready') {
            return migrate_result('blocked', 'Assign the unambiguous owners first.');
        }
    }
    $rows = migrate_unowned_rows();
    if ($rootError !== null) {
        $hold = [];
        foreach ($rows as $row) {
            $row['decision'] = '';
            $row['reason'] = 'The collections folder could not be read, so choose an owner for this video.';
            $hold[] = $row;
        }
    } else {
        [, $hold] = migrate_split_rows($rows);
    }
    if ($hold === []) {
        return migrate_result('complete', 'Every video has an owner.');
    }
    $collections = migrate_known_collections()['list'];
    if ($collections === []) {
        return migrate_result('blocked', 'There is no collection to assign yet. Approve one, then come back.', $hold);
    }
    $count = count($hold);
    return migrate_result('ready', $count . ($count === 1 ? ' video still has' : ' videos still have') . ' no owner.', $hold, $collections);
}

function migrate_assign_owner(string $jobId, string $collection): string
{
    if (!is_content_id($jobId)) {
        throw new InvalidArgumentException('That video id is not valid.');
    }
    $status = migrate_status_owner_resolve();
    if ($status['state'] === 'blocked') {
        throw new RuntimeException($status['summary']);
    }
    if ($status['state'] === 'complete') {
        throw new RuntimeException('Every video already has an owner.');
    }
    $known = migrate_known_collections()['known'];
    $slug = $known[strtolower(trim($collection))] ?? null;
    if ($slug === null) {
        throw new InvalidArgumentException('Choose a collection.');
    }
    $statement = db()->prepare("UPDATE jobs SET owner_collection=?, updated_at=CURRENT_TIMESTAMP WHERE id=? AND (owner_collection IS NULL OR TRIM(owner_collection) = '')");
    $statement->execute([$slug, $jobId]);
    if ($statement->rowCount() === 1) {
        return 'Assigned ' . $slug . ' as the owner.';
    }
    $job = job_by_id($jobId);
    if ($job === null) {
        throw new InvalidArgumentException('That video was not found.');
    }
    $owner = job_owner_collection($job);
    if ($owner !== null) {
        throw new RuntimeException('That video already has an owner (' . $owner . '). It was left unchanged.');
    }
    throw new RuntimeException('Could not assign an owner.');
}

/**
 * @return array{state: string, summary: string, rows: list<array{id: string, title: string, source: string, placements: string, decision: string, reason: string}>, collections: list<string>, warning: bool}
 */
function migrate_status_owner_required(): array
{
    $resolve = migrate_status_owner_resolve();
    if ($resolve['state'] !== 'complete') {
        return migrate_result('blocked', 'Every video needs an owner first.');
    }
    $column = migrate_owner_column();
    if ($column === null) {
        return migrate_result('blocked', 'Add the owner column first.');
    }
    if (!$column['nullable']) {
        return migrate_result('complete', 'The owner column already requires a value.');
    }
    $count = (int) db()->query('SELECT COUNT(*) FROM jobs')->fetchColumn();
    $summary = $count === 0
        ? 'There are no videos. The column can now require an owner.'
        : 'All ' . $count . ($count === 1 ? ' video has' : ' videos have') . ' an owner. The column can now require one.';
    return migrate_result('ready', $summary);
}

function migrate_apply_owner_required(): string
{
    $status = migrate_status_owner_required();
    if ($status['state'] === 'blocked') {
        throw new RuntimeException($status['summary']);
    }
    if ($status['state'] === 'complete') {
        return $status['summary'];
    }
    $missing = migrate_unowned_count();
    if ($missing > 0) {
        throw new RuntimeException($missing . ($missing === 1 ? ' video still has' : ' videos still have') . ' no owner.');
    }
    $column = migrate_owner_column();
    if ($column === null) {
        throw new RuntimeException('Add the owner column first.');
    }
    if (!$column['nullable']) {
        return 'The owner column already requires a value.';
    }
    db()->exec('ALTER TABLE jobs MODIFY owner_collection VARCHAR(64) NOT NULL');
    return 'The owner column now requires a value.';
}

/**
 * Owners already stored. Read-only. Empty when the column is not there yet.
 *
 * @return list<array{id: string, title: string, owner: string, source: string, placements: string}>
 */
function migrate_owned_rows(): array
{
    if (migrate_owner_column() === null || !migrate_has_table('placements')) {
        return [];
    }
    $sql = "SELECT j.id, j.title, j.owner_collection, j.source_path,
        GROUP_CONCAT(CONCAT(p.collection, ' / ', p.logical_key) ORDER BY p.collection, p.logical_key SEPARATOR ', ') AS placements
        FROM jobs j
        LEFT JOIN placements p ON p.job_id = j.id
        WHERE j.owner_collection IS NOT NULL AND TRIM(j.owner_collection) <> ''
        GROUP BY j.id, j.title, j.owner_collection, j.source_path
        ORDER BY j.owner_collection, j.title, j.id";
    $rows = [];
    foreach (db()->query($sql) as $job) {
        if (!is_array($job) || !is_string($job['id'] ?? null) || !is_string($job['owner_collection'] ?? null)) {
            continue;
        }
        $title = is_string($job['title'] ?? null) ? trim($job['title']) : '';
        $source = is_string($job['source_path'] ?? null) ? $job['source_path'] : '';
        $placements = is_string($job['placements'] ?? null) ? $job['placements'] : '';
        $rows[] = [
            'id' => $job['id'],
            'title' => $title === '' ? $job['id'] : $title,
            'owner' => $job['owner_collection'],
            'source' => $source === '' ? '—' : $source,
            'placements' => $placements === '' ? '—' : $placements,
        ];
    }
    return $rows;
}
