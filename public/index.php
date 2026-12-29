<?php

declare(strict_types=1);

use ValkeySimply\Session;

$config = require dirname(__DIR__).'/bootstrap.php';

valkey_simply_headers();
header('Content-Type: text/html; charset=utf-8');

$session = Session::forRequest($config);
$grant = $session->grant();
$e = static fn (?string $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$title = (string) $config->get('title');
$version = trim((string) @file_get_contents(dirname(__DIR__).'/VERSION')) ?: 'dev';
$asset = static fn (string $path): string => $path.'?v='.rawurlencode($version);
$panelUrl = is_string($config->get('panel_url')) ? $config->get('panel_url') : '';
// The logo is written into the page, so its letters can follow the theme.
$logo = static fn (): string => (string) file_get_contents(__DIR__.'/assets/logo.svg');
$icon = static fn (string $name): string => '<svg class="icon" aria-hidden="true"><use href="'.$e($asset('assets/icons.svg')).'#'.$name.'"/></svg>';
// The theme chosen, kept in a cookie by preferences.js. The signed-out page
// is the control panel's, which is the same in either.
$theme = $grant === null ? 'light' : (in_array($_COOKIE['theme'] ?? null, ['light', 'dark'], true) ? $_COOKIE['theme'] : null);
// The panel's blank slate: three rows of a list, the front one raised.
$slateArt = '<div class="slate-art" aria-hidden="true"><div class="slate-row"><i></i><span></span></div><div class="slate-row"><i></i><span></span></div>'
    .'<div class="slate-row slate-row--front"><i></i><div><span></span><span></span></div></div></div>';
?><!doctype html>
<html lang="en"<?= $theme === null ? '' : ' data-theme="'.$theme.'"' ?>>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title><?= $e($grant !== null ? $grant['label'].' - '.$title : $title) ?></title>
    <meta name="application-name" content="<?= $e($title) ?>">
    <link rel="icon" href="<?= $e($asset('assets/icon.svg')) ?>" type="image/svg+xml">
    <script src="<?= $e($asset('assets/preferences.js')) ?>"></script>
    <link rel="stylesheet" href="<?= $e($asset('assets/app.css')) ?>">
<?php if ($grant !== null) { ?>
<?php foreach (['inter-v20-latin_latin-ext-400', 'inter-v20-latin_latin-ext-500', 'inter-v20-latin_latin-ext-600', 'Matter-TRIAL-Regular'] as $font) { ?>
<?php if (is_file(__DIR__.'/assets/fonts/'.$font.'.woff2')) { ?>
    <link rel="preload" href="assets/fonts/<?= $font ?>.woff2" as="font" type="font/woff2" crossorigin>
<?php } ?>
<?php } ?>
    <meta name="csrf-token" content="<?= $e($session->csrf()) ?>">
    <script src="<?= $e($asset('assets/app.js')) ?>" defer></script>
    <script src="<?= $e($asset('assets/vendor/alpine.csp.min.js')) ?>" defer></script>
<?php } ?>
</head>
<body>
<?php if ($grant === null) { ?>
    <main class="signed-out">
        <div class="backdrop" aria-hidden="true">
            <div class="backdrop-pattern">
<?php for ($copy = 0; $copy < 4; $copy++) { ?>
                <img src="<?= $e($asset('assets/backdrop.webp')) ?>" alt="" width="3989" height="2376" decoding="async">
<?php } ?>
            </div>
        </div>
        <header>
            <div class="logo"><?= $logo() ?></div>
        </header>
        <div class="signed-out-card">
            <h1>Sign In to Your Cache</h1>
            <p>You are not signed in, or your session has ended.</p>
            <p class="muted">Open <?= $e($title) ?> again from your control panel to start a new session.</p>
<?php if ($panelUrl !== '') { ?>
            <a class="btn btn--primary btn--sm" href="<?= $e($panelUrl) ?>" rel="noopener">Go to the Control Panel</a>
<?php } ?>
        </div>
        <footer>
            <p>&copy; <?= date('Y') ?> upsimply. All rights reserved.</p>
        </footer>
    </main>
<?php } else { ?>
<div class="app" x-data="valkeySimply" x-cloak x-effect="syncUrl()" @keydown.window="shortcut($event)">
    <header class="topbar">
        <div class="brand">
            <div class="logo"><?= $logo() ?></div>
        </div>
        <div class="topbar-main">
            <div class="menu db-picker" x-data="dbPicker" @click.outside="close()" @keydown.escape.stop="close(true)" x-show="databases.length">
                <button type="button" class="db-crumb" x-ref="trigger" @click="toggle()" :disabled="busy" aria-haspopup="listbox" :aria-expanded="open ? 'true' : 'false'" title="Change database">
                    <span x-text="'Database ' + db"></span>
                    <?= $icon('down') ?>
                </button>
                <div class="menu-items db-menu" x-show="open" x-transition.opacity>
                    <input type="search" x-ref="filter" x-model="query" @input="active = 0" @keydown.down.prevent="move(1)" @keydown.up.prevent="move(-1)" @keydown.enter.prevent="choose(matches()[active])"
                        placeholder="Filter databases" aria-label="Filter databases" autocomplete="off" spellcheck="false">
                    <ul role="listbox" x-ref="list" aria-label="Databases">
                        <template x-for="(database, i) in matches()" :key="database.db">
                            <li role="option" :aria-selected="database.db === db ? 'true' : 'false'" :class="{ active: i === active, current: database.db === db }"
                                @click="choose(database)" @mousemove="active = i">
                                <span x-text="'Database ' + database.db"></span>
                                <span class="db-keys" x-text="keyCount(database.keys)"></span>
                            </li>
                        </template>
                    </ul>
                    <p class="empty" x-show="matches().length === 0">No databases match.</p>
                </div>
            </div>
        </div>
        <div class="menu account" x-data="{ open: false }" @click.outside="open = false" @keydown.escape="open = false">
            <button type="button" class="account-button" @click="open = !open" aria-haspopup="menu" :aria-expanded="open ? 'true' : 'false'" :title="session.label">
                <span x-text="session.label"></span>
                <?= $icon('down') ?>
            </button>
            <div class="menu-items right" x-show="open" x-transition.opacity.duration.150ms>
                <div class="menu-heading">
                    <strong x-text="session.label"></strong>
                    <span class="muted" x-show="serverName()" x-text="serverName()"></span>
                </div>
                <div class="menu-switches">
                    <span>Theme</span>
                    <div class="switch" role="group" aria-label="Theme">
                        <button type="button" data-theme-choice="light" title="Light" aria-label="Light"><?= $icon('light-mode') ?></button>
                        <button type="button" data-theme-choice="dark" title="Dark" aria-label="Dark"><?= $icon('dark-mode') ?></button>
                    </div>
                </div>
                <div class="menu-group">
                    <button type="button" @click="open = false; openInfo()" :disabled="busy">Server</button>
                    <form method="post" action="logout.php">
                        <input type="hidden" name="csrf" :value="csrf">
                        <button type="submit" :disabled="busy">Sign Out</button>
                    </form>
                </div>
            </div>
        </div>
    </header>

    <main class="layout" :class="{ 'has-detail': current }">
        <aside class="sidebar">
            <button type="button" class="btn btn--primary new-key" @click="openCreate()" :disabled="busy">New Key</button>

            <form class="search" @submit.prevent="submitSearch()">
                <div class="search-field">
                    <input type="search" x-ref="search" x-model="query" @keydown.escape="clearSearch()" placeholder="Search keys" aria-label="Search keys, or a glob like user:*" title="Search keys, or a glob like user:*" autocomplete="off" spellcheck="false">
                    <kbd x-show="!query" title="Press / to search the keys" aria-hidden="true">/</kbd>
                    <button type="button" class="btn btn--ghost btn--xs btn--icon" x-show="query" @click="clearSearch()" title="Clear the search" aria-label="Clear the search"><?= $icon('close') ?></button>
                </div>
                <select x-model="type" @change="submitSearch()" :disabled="busy" aria-label="Filter by type">
                    <option value="">All Types</option>
                    <template x-for="option in types" :key="option">
                        <option :value="option" x-text="typeName(option)"></option>
                    </template>
                </select>
            </form>

            <div class="keys-head">
                <input type="checkbox" :checked="allSelected()" @change="toggleAll($event.target.checked)" :disabled="keys.length === 0" aria-label="Select all loaded keys" title="Select all loaded keys">
                <span class="list-status parts">
                    <template x-for="part in keysStatus()" :key="part"><span x-text="part"></span></template>
                </span>
                <button type="button" class="btn btn--ghost btn--sm btn--icon" @click="submitSearch()" :disabled="busy" :class="{ 'is-loading': loading }" title="Reload the keys" aria-label="Reload the keys"><?= $icon('refresh') ?></button>
                <div class="menu" x-data="{ open: false }" @click.outside="open = false">
                    <button type="button" class="btn btn--ghost btn--sm" @click="open = !open" :disabled="busy" aria-haspopup="menu" :aria-expanded="open ? 'true' : 'false'">Bulk <?= $icon('down') ?></button>
                    <div class="menu-items right" x-show="open" x-transition.opacity @click="open = false">
                        <button type="button" @click="exportMatching('json')">Export Matching Keys as JSON</button>
                        <button type="button" @click="exportMatching('redis')">Export Matching Keys for redis-cli</button>
                        <button type="button" @click="openImport()">Import Keys…</button>
                        <hr>
                        <button type="button" class="danger" @click="confirmDeleteMatching()">Delete All Matching Keys…</button>
                    </div>
                </div>
            </div>

            <div class="selection" x-show="selected.length" x-transition.opacity>
                <span x-text="selected.length.toLocaleString() + ' selected'"></span>
                <button type="button" class="link" @click="exportSelected('json')" :disabled="busy">Export</button>
                <button type="button" class="link danger" @click="confirmDeleteSelected()" :disabled="busy">Delete</button>
                <button type="button" class="link" @click="selected = []">Clear</button>
            </div>

            <ul class="keys" x-ref="keys" aria-label="Keys" :aria-busy="loading ? 'true' : 'false'">
                <template x-for="item in keys" :key="item.id">
                    <li :class="{ active: current && current.id === item.id, picked: selected.includes(item.id) }">
                        <input type="checkbox" :value="item.id" x-model="selected" :aria-label="'Select ' + item.label">
                        <button type="button" class="key-row" @click="open(item.id)" :disabled="busy" :title="item.label">
                            <span class="badge" x-text="typeLabel(item.type)"></span>
                            <span class="key-name" x-text="keyName(item)"></span>
                            <span class="key-ttl" x-show="item.ttl >= 0 && keyLoading !== item.id" x-text="ttlShort(item.ttl)" :title="'Expires in ' + ttlLong(item.ttl)"></span>
                            <span class="spinner small" x-show="keyLoading === item.id" aria-label="Loading"></span>
                        </button>
                    </li>
                </template>
            </ul>

            <div class="list-footer">
                <div class="slate small" x-show="!loading && keys.length === 0">
                    <h4 x-text="emptyKeys().title"></h4>
                    <p x-text="emptyKeys().text"></p>
                    <div class="slate-actions">
                        <button type="button" class="btn btn--outline btn--sm" @click="emptyKeysAction()" :disabled="busy" x-text="emptyKeys().action"></button>
                    </div>
                </div>
                <button type="button" class="btn btn--outline btn--sm btn--preloader" x-show="cursor !== '0' && keys.length" @click="loadMore()" :disabled="busy" :class="{ 'is-loading': loading }"><span class="preloader" aria-hidden="true"></span><span>Load More</span></button>
                <span class="spinner" x-show="loading && keys.length === 0" aria-label="Loading"></span>
            </div>
        </aside>

        <section class="detail" aria-live="polite">
            <template x-if="!current">
                <div class="placeholder">
                    <span class="spinner" x-show="keyLoading" aria-label="Loading"></span>
                    <div class="slate" x-show="!keyLoading">
                        <?= $slateArt ?>
                        <h3>Select a Key to See What It Holds</h3>
                        <p>Its value opens here, ready to edit. Press <kbd>/</kbd> to search the keys, or <kbd>n</kbd> for a new one.</p>
                        <div class="slate-actions">
                            <button type="button" class="btn btn--outline btn--sm" @click="openCreate()" :disabled="busy">New Key</button>
                        </div>
                    </div>
                </div>
            </template>

            <template x-if="current">
                <div class="key-detail" :class="{ 'is-loading': keyLoading === current.id }" :aria-busy="keyLoading === current.id ? 'true' : 'false'">
                    <div class="detail-head">
                        <button type="button" class="btn btn--ghost btn--sm back" @click="current = null"><?= $icon('back') ?>Keys</button>
                        <div class="title">
                            <span class="crumb" x-text="'Database ' + db"></span>
                            <h1 x-text="current.label"></h1>
                        </div>
                        <div class="meta-items">
                            <span x-text="typeName(current.type)"></span>
                            <span x-show="current.type === 'string' && current.format" x-text="formatName(current.format)"></span>
                            <span x-text="lengthLabel(current)"></span>
                            <span x-show="current.memory !== null" x-text="bytes(current.memory) + ' in memory'"></span>
                            <span x-show="current.encoding" x-text="current.encoding + ' encoding'"></span>
                            <span x-text="current.ttl >= 0 ? 'Expires in ' + ttlLong(current.ttl) : 'No expiry'"></span>
                        </div>
                        <div class="head-row">
                            <div class="tabs" role="tablist" x-show="current.type === 'string' && current.pretty">
                                <button type="button" role="tab" :aria-selected="view === 'edit'" @click="view = 'edit'">Value</button>
                                <button type="button" role="tab" :aria-selected="view === 'pretty'" @click="view = 'pretty'" x-text="current.format === 'serialized' ? 'PHP (Decoded)' : 'JSON (Formatted)'"></button>
                            </div>
                            <div class="head-actions">
                                <button type="button" class="btn btn--primary btn--sm" x-show="isCollection()" @click="openItem(null)" :disabled="busy" x-text="addLabel()"></button>
                                <button type="button" class="btn btn--outline btn--sm btn--preloader" @click="! busy && reload()" :disabled="busy" :class="{ 'is-loading': keyLoading === current.id }"><span class="preloader" aria-hidden="true"></span><span>Refresh</span></button>
                                <button type="button" class="btn btn--outline btn--sm" @click="openRename()" :disabled="busy">Rename…</button>
                                <button type="button" class="btn btn--outline btn--sm" @click="openTtl()" :disabled="busy">Expiry…</button>
                                <button type="button" class="btn btn--outline btn--sm" @click="exportIds([current.id], 'json')" :disabled="busy">Export</button>
                                <button type="button" class="btn btn--outline btn--danger btn--sm" @click="confirmDeleteCurrent()" :disabled="busy">Delete…</button>
                            </div>
                        </div>
                    </div>

                    <!-- String -->
                    <template x-if="current.type === 'string'">
                        <div class="value">
                            <p class="notice" x-show="current.truncated">This value is larger than can be shown here, so it is cut off and cannot be edited. Export the key to get all of it.</p>
                            <textarea x-show="view === 'edit'" class="editor" x-model="draft.text" :readonly="current.truncated" spellcheck="false" aria-label="Value"></textarea>
                            <pre x-show="view === 'pretty'" class="editor pretty" x-text="current.pretty"></pre>
                            <div class="value-actions" x-show="view === 'edit' && !current.truncated">
                                <label class="check">
                                    <input type="checkbox" x-model="draft.base64" :disabled="current.format === 'binary'" @change="toggleDraftBase64()">
                                    <span>Edit as Base64</span>
                                </label>
                                <button type="button" class="btn btn--outline btn--sm" x-show="current.format === 'json'" @click="formatDraftJson()">Format JSON</button>
                                <span class="spacer"></span>
                                <button type="button" class="btn btn--outline btn--sm" x-show="draftChanged()" @click="resetDraft()" :disabled="busy">Discard Changes</button>
                                <button type="button" class="btn btn--primary btn--sm btn--preloader" :disabled="busy || !draftChanged()" :class="{ 'is-loading': action === 'save' }" @click="saveString()"><span class="preloader" aria-hidden="true"></span><span>Save</span></button>
                            </div>
                        </div>
                    </template>

                    <!-- Collections -->
                    <template x-if="isCollection()">
                        <div class="value">
                            <div class="table-wrap">
                                <table class="grid items">
                                    <thead>
                                        <tr>
                                            <th x-show="current.type === 'list'" class="num">Index</th>
                                            <th x-show="current.type === 'zset'" class="num">Score</th>
                                            <th x-show="current.type === 'stream'">Entry</th>
                                            <th x-show="current.type === 'hash'">Field</th>
                                            <th x-text="current.type === 'set' || current.type === 'zset' ? 'Member' : current.type === 'stream' ? 'Fields' : 'Value'"></th>
                                            <th class="row-end"><span class="sr-only">Actions</span></th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <template x-for="(item, i) in current.items" :key="i + ':' + (item.id || item.index || '')">
                                            <tr>
                                                <td x-show="current.type === 'list'" class="num" x-text="item.index"></td>
                                                <td x-show="current.type === 'zset'" class="num" x-text="item.score"></td>
                                                <td x-show="current.type === 'stream'" class="nowrap" x-text="item.id"></td>
                                                <td x-show="current.type === 'hash'" class="field"><span class="clamp" x-text="show(item.field)"></span></td>
                                                <td class="cell">
                                                    <template x-if="current.type !== 'stream'">
                                                        <span>
                                                            <span class="clamp" :class="{ binary: isBinaryValue(item) }" x-text="show(item.value !== undefined ? item.value : item.member)"></span>
                                                            <em class="truncated" x-show="item.truncated">Cut off</em>
                                                        </span>
                                                    </template>
                                                    <template x-if="current.type === 'stream'">
                                                        <dl class="fields">
                                                            <template x-for="(pair, j) in item.fields" :key="j">
                                                                <div><dt x-text="show(pair.field)"></dt><dd x-text="show(pair.value)"></dd></div>
                                                            </template>
                                                        </dl>
                                                    </template>
                                                </td>
                                                <td class="row-end">
                                                    <div class="row-edit">
                                                        <button type="button" class="btn btn--primary btn--xs" x-show="current.type !== 'stream'" @click="openItem(item)" :disabled="busy" x-text="item.truncated ? 'View' : 'Edit'"></button>
                                                        <button type="button" class="btn btn--outline btn--danger btn--xs" @click="confirmDeleteItem(item)" :disabled="busy">Delete</button>
                                                    </div>
                                                </td>
                                            </tr>
                                        </template>
                                    </tbody>
                                </table>
                                <div class="slate" x-show="current.items.length === 0">
                                    <?= $slateArt ?>
                                    <h4>Nothing on This Page</h4>
                                    <p>The key holds nothing here. Go back a page, or add to it.</p>
                                </div>
                            </div>
                            <div class="pager" x-show="hasPrev() || hasNext() || current.items.length">
                                <span class="muted small" x-text="pageLabel()"></span>
                                <span class="spacer"></span>
                                <button type="button" class="btn btn--outline btn--sm" x-show="hasPrev()" @click="page(-1)" :disabled="busy">Previous</button>
                                <button type="button" class="btn btn--outline btn--sm" x-show="hasNext()" @click="page(1)" :disabled="busy" x-text="usesCursor() ? 'Load More' : 'Next'"></button>
                            </div>
                        </div>
                    </template>

                    <template x-if="current.supported === false">
                        <div class="value">
                            <p class="notice">This key's type cannot be shown here. It can still be renamed, given an expiry, exported or deleted.</p>
                        </div>
                    </template>
                </div>
            </template>
        </section>
    </main>

    <!-- Dialog -->
    <div class="modal-backdrop" x-show="modal" @click.self="closeModal()" @keydown.escape.window="closeModal()">
        <div class="modal" x-ref="modal" tabindex="-1" @keydown.tab="trapFocus($event)" :class="{ wide: modal === 'info' }" role="dialog" aria-modal="true" :aria-label="modalTitle" x-show="modal">
            <header>
                <div class="modal-heading">
                    <h3 x-text="modalTitle"></h3>
                    <p x-show="modal === 'import'" x-text="'Into database ' + db + ', from a JSON export.'"></p>
                    <p x-show="modal === 'info'" x-text="serverName()"></p>
                </div>
                <button type="button" class="btn btn--outline btn--sm btn--icon" @click="closeModal()" :disabled="modalLocked()" aria-label="Close" title="Close"><?= $icon('close') ?></button>
            </header>

            <!-- New key -->
            <form x-show="modal === 'create'" @submit.prevent="create()">
                <label class="stack">Key Name <input type="text" x-model="form.key" required spellcheck="false" x-ref="createKey"></label>
                <label class="stack">Type
                    <select x-model="form.type">
                        <template x-for="option in types" :key="option"><option :value="option" x-text="typeName(option)"></option></template>
                    </select>
                </label>
                <label class="stack" x-show="['hash', 'stream'].includes(form.type)">Field <input type="text" x-model="form.field" spellcheck="false"></label>
                <label class="stack" x-show="['set', 'zset'].includes(form.type)">Member <input type="text" x-model="form.member" spellcheck="false"></label>
                <label class="stack" x-show="form.type === 'zset'">Score <input type="text" inputmode="decimal" x-model="form.score"></label>
                <label class="stack" x-show="['string', 'hash', 'list', 'stream'].includes(form.type)">Value <textarea x-model="form.value" rows="6" spellcheck="false"></textarea></label>
                <label class="stack">Expire After, in Seconds <input type="number" min="1" x-model="form.ttl" placeholder="Never"></label>
                <footer>
                    <button type="button" class="btn btn--outline btn--sm" @click="closeModal()">Cancel</button>
                    <button type="submit" class="btn btn--primary btn--sm btn--preloader" :disabled="busy" :class="{ 'is-loading': action === 'create' }"><span class="preloader" aria-hidden="true"></span><span>Create Key</span></button>
                </footer>
            </form>

            <!-- Item of a collection -->
            <form x-show="modal === 'item'" @submit.prevent="saveItem()">
                <template x-if="current && current.type === 'stream'">
                    <div class="stream-fields">
                        <template x-for="(pair, j) in form.fields" :key="j">
                            <div class="row">
                                <input type="text" x-model="pair.field" placeholder="Field" aria-label="Field" spellcheck="false">
                                <input type="text" x-model="pair.value" placeholder="Value" aria-label="Value" spellcheck="false">
                            </div>
                        </template>
                        <button type="button" class="btn btn--outline btn--sm add-part" @click="form.fields.push({ field: '', value: '' })">Add Field</button>
                    </div>
                </template>
                <label class="stack" x-show="current && current.type === 'hash'">Field <input type="text" x-model="form.field" spellcheck="false" :readonly="form.readonly"></label>
                <label class="stack" x-show="current && current.type === 'zset'">Score <input type="text" inputmode="decimal" x-model="form.score" :readonly="form.readonly"></label>
                <label class="stack" x-show="current && current.type === 'list' && form.original === null">Position
                    <select x-model="form.side"><option value="tail">At the End</option><option value="head">At the Start</option></select>
                </label>
                <label class="stack" x-show="current && ['hash', 'list', 'set', 'zset'].includes(current.type)">
                    <span x-text="current && ['set', 'zset'].includes(current.type) ? 'Member' : 'Value'"></span>
                    <textarea x-model="form.value" rows="10" spellcheck="false" :readonly="form.readonly"></textarea>
                </label>
                <label class="check" x-show="current && current.type !== 'stream'">
                    <input type="checkbox" x-model="form.base64" :disabled="form.readonly">
                    <span>The value is Base64, for binary data</span>
                </label>
                <p class="notice" x-show="form.readonly">This value is cut off, so it is shown here but cannot be changed.</p>
                <footer>
                    <button type="button" class="btn btn--outline btn--sm" @click="closeModal()" x-text="form.readonly ? 'Close' : 'Cancel'"></button>
                    <button type="submit" class="btn btn--primary btn--sm btn--preloader" x-show="!form.readonly" :disabled="busy" :class="{ 'is-loading': action === 'item' }"><span class="preloader" aria-hidden="true"></span><span>Save</span></button>
                </footer>
            </form>

            <!-- Rename -->
            <form x-show="modal === 'rename'" @submit.prevent="rename()">
                <label class="stack">New Name <input type="text" x-model="form.key" required spellcheck="false"></label>
                <label class="check"><input type="checkbox" x-model="form.overwrite"> <span>Replace a key that already has this name</span></label>
                <footer>
                    <button type="button" class="btn btn--outline btn--sm" @click="closeModal()">Cancel</button>
                    <button type="submit" class="btn btn--primary btn--sm btn--preloader" :disabled="busy" :class="{ 'is-loading': action === 'rename' }"><span class="preloader" aria-hidden="true"></span><span>Rename</span></button>
                </footer>
            </form>

            <!-- Expiry -->
            <form x-show="modal === 'ttl'" @submit.prevent="saveTtl()">
                <label class="stack">Expire After, in Seconds <input type="number" min="1" x-model="form.ttl" placeholder="Never: leave empty to keep the key"></label>
                <div class="presets">
                    <template x-for="preset in ttlPresets" :key="preset[1]">
                        <button type="button" class="btn btn--outline btn--xs" :class="{ 'is-active': isPreset(preset) }" @click="form.ttl = preset[1]" x-text="preset[0]"></button>
                    </template>
                </div>
                <footer>
                    <button type="button" class="btn btn--outline btn--sm" @click="closeModal()">Cancel</button>
                    <button type="submit" class="btn btn--primary btn--sm btn--preloader" :disabled="busy" :class="{ 'is-loading': action === 'ttl' }"><span class="preloader" aria-hidden="true"></span><span x-text="form.ttl ? 'Set Expiry' : 'Remove Expiry'"></span></button>
                </footer>
            </form>

            <!-- Confirm -->
            <div x-show="modal === 'confirm'">
                <p x-text="confirmation.message"></p>
                <label class="stack" x-show="confirmation.phrase"><span>Type <code x-text="confirmation.phrase"></code> to confirm</span>
                    <input type="text" x-model="form.phrase" autocomplete="off" spellcheck="false">
                </label>
                <p class="loading-line" x-show="confirmation.progress"><span class="spinner small"></span><span x-text="confirmation.progress"></span></p>
                <footer>
                    <button type="button" class="btn btn--outline btn--sm" @click="closeModal()" :disabled="action === 'confirm'">Cancel</button>
                    <button type="button" class="btn btn--danger btn--sm btn--preloader" :disabled="busy || confirmationLocked()" :class="{ 'is-loading': action === 'confirm' }" @click="runConfirmation()"><span class="preloader" aria-hidden="true"></span><span x-text="confirmation.action || 'Delete'"></span></button>
                </footer>
            </div>

            <!-- Import -->
            <form x-show="modal === 'import'" @submit.prevent="importFile()">
                <label class="stack">File <input type="file" x-ref="importFile" accept=".json,application/json" required :disabled="action === 'import'"></label>
                <fieldset>
                    <legend>Keys That Already Exist</legend>
                    <label class="check"><input type="radio" value="skip" x-model="form.mode"> <span>Keep them, and skip the ones in the file</span></label>
                    <label class="check"><input type="radio" value="replace" x-model="form.mode"> <span>Replace them with the ones in the file</span></label>
                </fieldset>
                <div class="result" x-show="importResult">
                    <p class="parts">
                        <span x-text="importResult ? importResult.imported.toLocaleString() + ' imported' : ''"></span>
                        <span x-text="importResult ? importResult.skipped.toLocaleString() + ' skipped' : ''"></span>
                        <span x-text="importResult ? importResult.failed.length.toLocaleString() + ' failed' : ''"></span>
                    </p>
                    <ul class="failures" x-show="importResult && importResult.failed.length">
                        <template x-for="(failure, k) in (importResult ? importResult.failed.slice(0, 50) : [])" :key="k">
                            <li><code x-text="failure.key"></code> <span x-text="failure.error"></span></li>
                        </template>
                    </ul>
                </div>
                <footer>
                    <button type="button" class="btn btn--outline btn--sm" @click="closeModal()" :disabled="action === 'import'">Close</button>
                    <button type="submit" class="btn btn--primary btn--sm btn--preloader" :disabled="busy" :class="{ 'is-loading': action === 'import' }"><span class="preloader" aria-hidden="true"></span><span>Import</span></button>
                </footer>
            </form>

            <!-- Server -->
            <div x-show="modal === 'info'" class="info" :aria-busy="infoLoading ? 'true' : 'false'">
                <p class="loading-line" x-show="infoLoading && !info"><span class="spinner small"></span> Loading the server's details…</p>
                <p class="notice" x-show="info && !info.available">The server's details are not open to this account, so the key counts below may be incomplete.</p>
                <dl class="info-grid" x-show="info && info.available">
                    <template x-for="row in infoRows()" :key="row[0]">
                        <div><dt x-text="row[0]"></dt><dd x-text="row[1]"></dd></div>
                    </template>
                </dl>
                <h4>Databases</h4>
                <div class="table-wrap">
                    <table class="grid">
                        <thead><tr><th>Database</th><th class="num">Keys</th><th class="num">With an Expiry</th></tr></thead>
                        <tbody>
                            <template x-for="database in infoDatabases()" :key="database.db">
                                <tr :class="{ selected: database.db === db }"><td x-text="'Database ' + database.db"></td><td class="num" x-text="database.keys.toLocaleString()"></td><td class="num" x-text="database.expires.toLocaleString()"></td></tr>
                            </template>
                        </tbody>
                    </table>
                </div>
                <footer>
                    <button type="button" class="btn btn--outline btn--sm btn--preloader" @click="refreshDatabases()" :disabled="busy" :class="{ 'is-loading': infoLoading }"><span class="preloader" aria-hidden="true"></span><span>Refresh</span></button>
                    <button type="button" class="btn btn--primary btn--sm" @click="closeModal()">Close</button>
                </footer>
            </div>
        </div>
    </div>

    <form x-ref="exportForm" method="post" action="export.php" class="sr-only" aria-hidden="true">
        <input type="hidden" name="csrf" :value="csrf">
        <input type="hidden" name="ids">
        <input type="hidden" name="pattern">
        <input type="hidden" name="type">
        <input type="hidden" name="format">
        <input type="hidden" name="db">
    </form>

    <div class="toasts" aria-live="assertive">
        <template x-for="toast in toasts" :key="toast.id">
            <div class="toast" :class="toast.kind" x-text="toast.message" @click="dismiss(toast.id)"></div>
        </template>
    </div>

    <div class="session-ended" x-show="signedOut">
        <div class="card" role="alertdialog" aria-modal="true" aria-labelledby="session-ended-title">
            <h2 id="session-ended-title">Your Session Has Ended</h2>
            <p>Open <?= $e($title) ?> again from your control panel to continue.</p>
<?php if ($panelUrl !== '') { ?>
            <a class="btn btn--primary btn--sm" href="<?= $e($panelUrl) ?>" rel="noopener">Go to the Control Panel</a>
<?php } ?>
        </div>
    </div>
</div>
<?php } ?>
</body>
</html>
