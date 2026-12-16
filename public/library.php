<?php
// Library tab. The list is loaded for the collection selected above.

require_once dirname(__DIR__) . '/src/bootstrap.php';
require_once dirname(__DIR__) . '/src/dashboard.php';

admin_auth();

$dashboard = dashboard_begin('library');
$catalogUrl = $dashboard['collection'] === ''
    ? ''
    : public_url('/watch/' . rawurlencode($dashboard['collection']) . '/catalog.json');
?>
<p class="muted note"><span id="library-count">Videos</span> in the collection selected above. Previous and Next stay on that collection.<?php if ($catalogUrl !== ''): ?> <a href="<?= e($catalogUrl) ?>" target="_blank" rel="noopener">JSON Catalog</a> <button type="button" class="texty" data-copy="<?= e($catalogUrl) ?>" title="Copy catalog link" aria-label="Copy catalog link">Copy</button><?php endif; ?></p>
<div class="form-row library-tools">
    <label>Search
        <input id="library-search" type="search" placeholder="Title, file, key, tag, or SHA-256">
    </label>
    <label>Sort
        <select id="library-sort">
            <option value="key:asc" selected>Logical key</option>
            <option value="key:desc">Logical key, reverse</option>
            <option value="title:asc">Title</option>
            <option value="title:desc">Title, reverse</option>
            <option value="created:desc">Newest</option>
            <option value="created:asc">Oldest</option>
            <option value="views:desc">Views, most</option>
            <option value="views:asc">Views, fewest</option>
        </select>
    </label>
</div>
<table>
    <thead>
        <tr><th>Title</th><th>Collection</th><th>Status</th><th>Views</th><th>Completed</th><th></th></tr>
    </thead>
    <tbody id="library"></tbody>
</table>
<p class="pager">
    <button type="button" class="texty" id="library-prev">Previous</button>
    <span id="library-page" class="muted"></span>
    <button type="button" class="texty" id="library-next">Next</button>
</p>
<?php
dashboard_end('library');
