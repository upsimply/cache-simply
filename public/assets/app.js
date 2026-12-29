/*
 * Valkey Simply UI (upsimply cache). Plain Alpine.js, no build step.
 *
 * Values from the API are either a string (valid UTF-8) or {"$b64": "..."}
 * for binary data, and are sent back in the same shape.
 */
document.addEventListener('alpine:init', () => {
    const TTL_PRESETS = [['1 Minute', 60], ['1 Hour', 3600], ['1 Day', 86400], ['1 Week', 604800], ['30 Days', 2592000]];
    const TYPE_NAMES = { string: 'String', hash: 'Hash', list: 'List', set: 'Set', zset: 'Sorted Set', stream: 'Stream' };
    const FORMAT_NAMES = { json: 'JSON', serialized: 'PHP serialized', text: 'Text', binary: 'Binary' };
    const GLOB = /[*?[\]]/;

    const isBinary = (value) => value !== null && typeof value === 'object' && '$b64' in value;

    // What held the keyboard before a dialog opened, to hand it back.
    let focusBefore = null;

    const utf8ToBase64 = (text) => {
        const bytes = new TextEncoder().encode(text);
        let binary = '';
        bytes.forEach((byte) => { binary += String.fromCharCode(byte); });
        return btoa(binary);
    };

    const base64ToUtf8 = (b64) => {
        const binary = atob(b64);
        const bytes = Uint8Array.from(binary, (char) => char.charCodeAt(0));
        return new TextDecoder('utf-8', { fatal: true }).decode(bytes);
    };

    // The newest export format this build reads, and how an import is cut
    // up: a batch is closed at whichever of the two limits it reaches first.
    const IMPORT_FORMAT_VERSION = 1;
    const IMPORT_BATCH_KEYS = 500;
    const IMPORT_BATCH_CHARACTERS = 2 * 1024 * 1024;

    function* importBatches(entries) {
        let batch = [];
        let size = 0;

        for (const entry of entries) {
            const length = JSON.stringify(entry).length;

            if (batch.length > 0 && (batch.length >= IMPORT_BATCH_KEYS || size + length > IMPORT_BATCH_CHARACTERS)) {
                yield batch;
                batch = [];
                size = 0;
            }

            batch.push(entry);
            size += length;
        }

        if (batch.length > 0) {
            yield batch;
        }
    }

    Alpine.data('valkeySimply', () => ({
        csrf: document.querySelector('meta[name="csrf-token"]').content,
        session: { label: '', databases: 16, prefix: null },
        types: ['string', 'hash', 'list', 'set', 'zset', 'stream'],
        ttlPresets: TTL_PRESETS,
        databases: [],
        db: 0,

        query: '',
        type: '',
        // What the list is showing, as opposed to what is being typed: the URL
        // records these, so a reload repeats the search that was last run.
        appliedQuery: '',
        appliedType: '',
        urlReady: false,
        pattern: '*',
        keys: [],
        cursor: '0',
        loading: false,
        selected: [],

        current: null,
        view: 'edit',
        draft: { text: '', base64: false, original: '' },
        itemCursor: '0',
        cursorStack: [],

        modal: null,
        modalTitle: '',
        form: {},
        confirmation: {},
        info: null,
        infoLoading: false,
        importResult: null,

        // Requests in flight, the user action running (by name, so its own
        // button can show a spinner), and the key being opened. `keyRequest`
        // numbers the key loads, so a response to an older click never lands
        // over a newer one.
        pending: 0,
        action: null,
        keyLoading: null,
        keyRequest: 0,

        toasts: [],
        signedOut: false,

        /**
         * True while anything is in flight, or while an action made of several
         * requests is between two of them. Every control that starts a request
         * is disabled on it.
         */
        get busy() {
            return this.pending > 0 || this.action !== null;
        },

        async init() {
            const url = new URLSearchParams(window.location.search);

            this.$watch('modal', (modal, before) => this.modalChanged(modal, before));

            try {
                this.session = await this.api('session');
                this.db = this.session.db;
                this.setDatabases([]);

                const db = Number.parseInt(url.get('db') ?? '', 10);

                if (Number.isInteger(db) && db >= 0 && db < this.session.databases) {
                    this.db = db;
                }

                // A search in the URL is a reload or a shared link, and wins
                // over the key prefix the sign-on opened on.
                this.query = url.has('q') ? url.get('q') : this.defaultQuery();

                if (this.types.includes(url.get('type'))) {
                    this.type = url.get('type');
                }

                await Promise.all([this.search(), this.refreshDatabases()]);
                await this.restoreKey(url);
            } catch (error) {
                this.fail(error);
            } finally {
                this.urlReady = true;
            }
        },

        /**
         * The search a fresh sign-on opens on: the key prefix it was issued
         * for, if any, escaped so it is matched literally.
         */
        defaultQuery() {
            return this.session.prefix ? this.session.prefix.replace(/[*?[\]\\]/g, '\\$&') + '*' : '';
        },

        /**
         * Reopen the key the URL names, on the page and tab it was left on.
         */
        async restoreKey(url) {
            const id = url.get('key');

            if (!id || !/^[A-Za-z0-9_-]+$/.test(id)) {
                return;
            }

            const page = {};
            const offset = Number.parseInt(url.get('offset') ?? '', 10);
            const cursor = url.get('cursor') ?? '';

            if (Number.isInteger(offset) && offset > 0) {
                page.offset = offset;
            }

            if (/^\d{1,20}$/.test(cursor) && cursor !== '0') {
                page.cursor = cursor;
            }

            await this.open(id, page, { guard: false });

            if (url.get('view') === 'pretty' && this.current && this.current.pretty) {
                this.view = 'pretty';
            }
        },

        /**
         * Write what the page is showing into its URL, replacing the history
         * entry rather than adding one, so a reload lands on the same page and
         * Back still leaves Valkey Simply instead of stepping through every click.
         *
         * Run from x-effect, so it re-runs whenever anything it reads changes.
         * `urlReady` is read first: until the URL has been restored, writing it
         * would overwrite the very state that is being restored.
         */
        syncUrl() {
            if (!this.urlReady) {
                return;
            }

            const params = new URLSearchParams();

            // Only a search other than the one the sign-on opened on is worth
            // recording -- an emptied search included, as `q=`, or a reload
            // would put the sign-on's filter back.
            if (this.appliedQuery !== this.defaultQuery()) {
                params.set('q', this.appliedQuery);
            }

            if (this.appliedType !== '') {
                params.set('type', this.appliedType);
            }

            if (this.db !== this.session.db) {
                params.set('db', String(this.db));
            }

            if (this.current) {
                params.set('key', this.current.id);

                if (this.usesCursor() && this.itemCursor !== '0') {
                    params.set('cursor', this.itemCursor);
                } else if (!this.usesCursor() && (this.current.offset || 0) > 0) {
                    params.set('offset', String(this.current.offset));
                }

                if (this.view === 'pretty') {
                    params.set('view', 'pretty');
                }
            }

            const search = params.toString();
            const next = window.location.pathname + (search === '' ? '' : '?' + search);

            if (next !== window.location.pathname + window.location.search) {
                window.history.replaceState(window.history.state, '', next);
            }
        },

        // ---- API ---------------------------------------------------------

        async api(action, { query = {}, body = null } = {}) {
            // The database travels with each request rather than living in the
            // session, so every tab works in the one its own URL names.
            const params = new URLSearchParams({ action, db: String(this.db) });
            Object.entries(query).forEach(([name, value]) => {
                if (value !== null && value !== undefined && value !== '') {
                    params.set(name, value);
                }
            });

            const options = body === null
                ? { headers: { Accept: 'application/json' } }
                : {
                    method: 'POST',
                    headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-Token': this.csrf },
                    body: JSON.stringify(body),
                };

            return this.request('api.php?' + params.toString(), options);
        },

        /**
         * Every request goes through here, so none can start or finish without
         * the interface knowing.
         */
        async request(url, options = {}) {
            this.pending++;

            try {
                const response = await this.send(url, { credentials: 'same-origin', ...options });
                return await this.unwrap(response);
            } finally {
                this.pending--;
            }
        },

        /**
         * Send a request, waiting out a 429. The server holds an account to
         * a few requests at once and turns one more away before doing any
         * of it, so the same request is sent again after the wait it names.
         * Past the last try the refusal is returned, and shown as an error.
         */
        async send(url, options, tries = 3) {
            for (let attempt = 1; ; attempt++) {
                const response = await fetch(url, options);

                if (response.status !== 429 || attempt >= tries) {
                    return response;
                }

                const seconds = Math.min(10, Math.max(1, Number(response.headers.get('Retry-After')) || 1));

                await new Promise((resolve) => { setTimeout(resolve, seconds * 1000); });
            }
        },

        async unwrap(response) {
            let payload = null;

            try {
                payload = await response.json();
            } catch {
                throw new Error(`Unexpected response from the server (${response.status}).`);
            }

            if (response.status === 401) {
                this.signedOut = true;
            }

            if (!response.ok) {
                throw new Error(payload.error || `Request failed (${response.status}).`);
            }

            return payload.data;
        },

        /**
         * Run a task, reporting its failure as a toast.
         *
         * A guarded task is a user action: it is refused while anything else
         * is running -- the disabled buttons say so, and this is what stops a
         * keyboard submit getting past them -- and it holds `action` until it
         * has finished, however many requests it makes. Unguarded tasks are the
         * follow-ups an action makes of its own, such as reloading a key.
         */
        async run(task, { success = null, name = 'task', guard = true } = {}) {
            if (guard && this.busy) {
                return undefined;
            }

            if (guard) {
                this.action = name;
            }

            try {
                const result = await task();

                if (success) {
                    this.notify(success);
                }

                return result;
            } catch (error) {
                this.fail(error);
                return undefined;
            } finally {
                if (guard) {
                    this.action = null;
                }
            }
        },

        // ---- Key list ----------------------------------------------------

        buildPattern() {
            const text = this.query.trim();

            if (text === '') {
                return '*';
            }

            return GLOB.test(text) ? text : '*' + text.replace(/\\/g, '\\\\') + '*';
        },

        submitSearch() {
            if (!this.busy) {
                this.search();
            }
        },

        async search() {
            this.appliedQuery = this.query.trim();
            this.appliedType = this.type;
            this.pattern = this.buildPattern();
            this.cursor = '0';
            this.keys = [];
            this.selected = [];
            await this.loadMore(true);
        },

        async loadMore(first = false) {
            if (this.loading || (!first && this.cursor === '0')) {
                return;
            }

            this.loading = true;

            try {
                const page = await this.api('scan', { query: { pattern: this.pattern, type: this.type, cursor: this.cursor } });
                const known = new Set(this.keys.map((key) => key.id));
                this.keys.push(...page.keys.filter((key) => !known.has(key.id)));
                this.cursor = page.cursor;
            } catch (error) {
                this.fail(error);
            } finally {
                this.loading = false;
            }
        },

        /**
         * What the list holds, set side by side: how many keys are loaded,
         * with a "+" while the scan has more to give.
         */
        keysStatus() {
            const count = this.keys.length;
            const parts = [this.cursor === '0' ? `${count.toLocaleString()} key${count === 1 ? '' : 's'}` : `${count.toLocaleString()}+ keys`];

            if (this.appliedType !== '') {
                parts.push(TYPE_NAMES[this.appliedType] || this.appliedType);
            }

            return parts;
        },

        /**
         * The blank slate under an empty list: a search that found nothing can
         * be cleared, and a database with nothing in it can be given a key.
         */
        emptyKeys() {
            if (this.appliedQuery !== '' || this.appliedType !== '') {
                return { title: 'No Keys Match', text: `Nothing in database ${this.db} matches ${this.pattern}${this.appliedType ? ' as a ' + (TYPE_NAMES[this.appliedType] || this.appliedType).toLowerCase() : ''}.`, action: 'Clear the Search', clears: true };
            }

            return { title: 'This Database Is Empty', text: `Database ${this.db} holds no keys yet.`, action: 'New Key', clears: false };
        },

        emptyKeysAction() {
            if (this.emptyKeys().clears) {
                this.clearSearch(true);
            } else {
                this.openCreate();
            }
        },

        /**
         * Empty the search, and with it the type filter when asked, and run it.
         */
        clearSearch(all = false) {
            this.query = '';

            if (all) {
                this.type = '';
            }

            this.submitSearch();
            this.$nextTick(() => this.$refs.search.focus());
        },

        toggleAll(checked) {
            this.selected = checked ? this.keys.map((key) => key.id) : [];
        },

        allSelected() {
            return this.keys.length > 0 && this.selected.length === this.keys.length;
        },

        upsertListed(meta) {
            const index = this.keys.findIndex((key) => key.id === meta.id);
            const row = { id: meta.id, key: meta.key, label: meta.label, type: meta.type, ttl: meta.ttl, length: meta.length, memory: meta.memory };

            if (index >= 0) {
                this.keys.splice(index, 1, row);
            } else {
                this.keys.unshift(row);
            }
        },

        dropListed(ids) {
            const gone = new Set(ids);
            this.keys = this.keys.filter((key) => !gone.has(key.id));
            this.selected = this.selected.filter((id) => !gone.has(id));

            if (this.current && gone.has(this.current.id)) {
                this.current = null;
            }
        },

        // ---- Databases -----------------------------------------------------

        setDatabases(counts) {
            const byDb = new Map(counts.map((entry) => [entry.db, entry]));
            this.databases = Array.from({ length: this.session.databases }, (_, db) => byDb.get(db) || { db, keys: 0, expires: 0 });
        },

        async refreshDatabases() {
            this.infoLoading = true;

            try {
                this.info = await this.api('info');
                this.setDatabases(this.info.databases);
            } catch {
                // The selector still works without counts.
            } finally {
                this.infoLoading = false;
            }
        },

        async selectDb() {
            await this.run(async () => {
                this.current = null;
                await this.search();
            }, { name: 'db' });
        },

        // ---- Key detail ----------------------------------------------------

        async open(id, page = {}, { guard = true } = {}) {
            if (guard && this.busy) {
                return;
            }

            const request = ++this.keyRequest;
            this.keyLoading = id;

            let detail;

            try {
                detail = await this.run(() => this.api('key', { query: { id, ...page } }), { guard: false });
            } finally {
                if (request === this.keyRequest) {
                    this.keyLoading = null;
                }
            }

            if (request !== this.keyRequest) {
                return;
            }

            if (!detail) {
                if (this.current && this.current.id === id) {
                    this.current = null;
                }
                return;
            }

            if (!this.current || this.current.id !== id) {
                this.view = 'edit';
                this.cursorStack = [];
            }

            this.current = detail;
            this.itemCursor = page.cursor || '0';
            this.upsertListed(detail);

            if (detail.type === 'string') {
                this.resetDraft();
            }
        },

        reload() {
            if (this.current) {
                const page = this.usesCursor() ? { cursor: this.itemCursor } : { offset: this.current.offset || 0 };
                return this.open(this.current.id, page, { guard: false });
            }

            return undefined;
        },

        resetDraft() {
            const value = this.current.value;
            const text = isBinary(value) ? value.$b64 : value;
            this.draft = { text, base64: isBinary(value), original: text };
        },

        toggleDraftBase64() {
            try {
                this.draft.text = this.draft.base64 ? utf8ToBase64(this.draft.text) : base64ToUtf8(this.draft.text);
                this.draft.original = this.draft.text;
            } catch {
                this.draft.base64 = true;
                this.notify('That value is not valid UTF-8 text, so it can only be edited as base64.', 'error');
            }
        },

        draftChanged() {
            return this.draft.text !== this.draft.original;
        },

        formatDraftJson() {
            try {
                this.draft.text = JSON.stringify(JSON.parse(this.draft.text), null, 2);
            } catch {
                this.notify('The value is not valid JSON.', 'error');
            }
        },

        encodeInput(text, base64) {
            return base64 ? { $b64: text.replace(/\s+/g, '') } : text;
        },

        async saveString() {
            const done = await this.run(
                () => this.api('string.set', { body: { id: this.current.id, value: this.encodeInput(this.draft.text, this.draft.base64) } }),
                { success: 'Saved.', name: 'save' },
            );

            if (done) {
                await this.reload();
            }
        },

        // ---- Collections -------------------------------------------------

        usesCursor() {
            return this.current && ['hash', 'set', 'stream'].includes(this.current.type);
        },

        itemNoun() {
            return { hash: 'field', set: 'member', zset: 'member' }[this.current.type] || 'item';
        },

        pageLabel() {
            const total = this.current.length.toLocaleString();

            if (this.usesCursor()) {
                return `${this.current.items.length.toLocaleString()} shown of ${total}`;
            }

            const from = (this.current.offset || 0) + 1;
            const to = (this.current.offset || 0) + this.current.items.length;
            return this.current.items.length ? `${from.toLocaleString()}–${to.toLocaleString()} of ${total}` : `0 of ${total}`;
        },

        hasPrev() {
            return this.usesCursor() ? this.cursorStack.length > 0 : (this.current.offset || 0) > 0;
        },

        hasNext() {
            if (this.usesCursor()) {
                return this.current.cursor && this.current.cursor !== '0';
            }

            return (this.current.offset || 0) + this.current.items.length < this.current.length;
        },

        page(direction) {
            if (this.usesCursor()) {
                if (direction > 0) {
                    this.cursorStack.push(this.itemCursor);
                    return this.open(this.current.id, { cursor: this.current.cursor });
                }

                return this.open(this.current.id, { cursor: this.cursorStack.pop() || '0' });
            }

            const offset = Math.max(0, (this.current.offset || 0) + direction * 100);
            return this.open(this.current.id, { offset });
        },

        openItem(item) {
            const type = this.current.type;
            const valueOf = (value) => (isBinary(value) ? value.$b64 : value);
            const main = item === null ? '' : valueOf(item.value !== undefined ? item.value : item.member);

            this.form = {
                original: item,
                field: item && type === 'hash' ? valueOf(item.field) : '',
                score: item && type === 'zset' ? item.score : '0',
                value: main,
                base64: item !== null && isBinary(item.value !== undefined ? item.value : item.member),
                side: 'tail',
                readonly: Boolean(item && item.truncated),
                fields: [{ field: '', value: '' }],
            };

            if (type === 'hash' && item && isBinary(item.field)) {
                this.form.readonly = true;
            }

            const noun = this.itemNoun().replace(/^./, (letter) => letter.toUpperCase());
            const verb = item === null ? (type === 'list' ? 'Push Value' : 'Add ' + noun) : (this.form.readonly ? 'View ' : 'Edit ') + noun;
            this.showModal('item', type === 'stream' ? 'Add Stream Entry' : verb);
        },

        async saveItem() {
            const { type, id } = this.current;
            const form = this.form;
            const original = form.original;
            const value = this.encodeInput(form.value, form.base64);
            let action;
            let body;

            switch (type) {
                case 'hash':
                    action = 'hash.set';
                    body = { id, field: form.field, value, original: original ? original.field : null };
                    break;
                case 'list':
                    action = original ? 'list.set' : 'list.push';
                    body = original ? { id, index: original.index, hash: original.hash, value } : { id, value, side: form.side };
                    break;
                case 'set':
                    action = 'set.set';
                    body = { id, member: value, original: original ? original.member : null };
                    break;
                case 'zset':
                    action = 'zset.set';
                    body = { id, member: value, score: form.score, original: original ? original.member : null };
                    break;
                case 'stream':
                    action = 'stream.add';
                    body = { id, fields: form.fields.filter((pair) => pair.field !== '') };
                    break;
                default:
                    return;
            }

            const done = await this.run(() => this.api(action, { body }), { success: 'Saved.', name: 'item' });

            if (done) {
                this.closeModal();
                await this.reload();
            }
        },

        confirmDeleteItem(item) {
            const { type, id } = this.current;
            const noun = { hash: 'field', list: 'element', set: 'member', zset: 'member', stream: 'entry' }[type];
            const request = {
                hash: () => ['hash.delete', { id, field: item.field }],
                list: () => ['list.delete', { id, index: item.index, hash: item.hash }],
                set: () => ['set.delete', { id, member: item.member }],
                zset: () => ['zset.delete', { id, member: item.member }],
                stream: () => ['stream.delete', { id, entry: item.id }],
            }[type]();

            this.confirm({
                title: `Delete the ${noun.replace(/^./, (letter) => letter.toUpperCase())}`,
                message: `Delete this ${noun} from ${this.current.label}? This cannot be undone.`,
                run: async () => {
                    await this.api(request[0], { body: request[1] });
                    this.notify(`Deleted the ${noun}.`);
                    await this.reload();
                },
            });
        },

        // ---- Create / rename / TTL / delete ------------------------------

        openCreate() {
            this.form = { key: this.pattern.endsWith('*') && !GLOB.test(this.pattern.slice(0, -1)) ? this.pattern.slice(0, -1) : '', type: 'string', field: '', member: '', score: '0', value: '', ttl: '' };
            this.showModal('create', 'New Key');
        },

        async create() {
            const form = this.form;
            const result = await this.run(() => this.api('create', {
                body: { key: form.key, type: form.type, field: form.field, member: form.member, score: form.score, value: form.value, ttl: form.ttl || null },
            }), { success: 'Key created.', name: 'create' });

            if (result) {
                this.closeModal();
                await this.open(result.id, {}, { guard: false });
            }
        },

        openRename() {
            const key = this.current.key;

            if (isBinary(key)) {
                this.notify('Keys that are not valid text cannot be renamed here.', 'error');
                return;
            }

            this.form = { key, overwrite: false };
            this.showModal('rename', 'Rename the Key');
        },

        async rename() {
            const oldId = this.current.id;
            const result = await this.run(
                () => this.api('rename', { body: { id: oldId, newKey: this.form.key, overwrite: this.form.overwrite } }),
                { success: 'Renamed.', name: 'rename' },
            );

            if (result) {
                this.closeModal();
                this.dropListed([oldId]);
                await this.open(result.id, {}, { guard: false });
            }
        },

        openTtl() {
            this.form = { ttl: this.current.ttl >= 0 ? Math.ceil(this.current.ttl / 1000) : '' };
            this.showModal('ttl', 'Set an Expiry');
        },

        async saveTtl() {
            const ttl = this.form.ttl === '' || this.form.ttl === null ? null : Number(this.form.ttl);
            const done = await this.run(
                () => this.api('expire', { body: { id: this.current.id, ttl } }),
                { success: ttl ? 'TTL set.' : 'Expiry removed.', name: 'ttl' },
            );

            if (done) {
                this.closeModal();
                await this.reload();
            }
        },

        confirmDeleteCurrent() {
            const { id, label } = this.current;
            this.confirm({
                title: 'Delete the Key',
                message: `Delete the key “${label}”? This cannot be undone.`,
                run: async () => {
                    await this.api('delete', { body: { ids: [id] } });
                    this.dropListed([id]);
                    this.notify('Key deleted.');
                },
            });
        },

        confirmDeleteSelected() {
            const ids = [...this.selected];
            this.confirm({
                title: ids.length === 1 ? 'Delete the Selected Key' : 'Delete the Selected Keys',
                message: `Delete ${ids.length.toLocaleString()} selected key${ids.length === 1 ? '' : 's'}? This cannot be undone.`,
                run: async () => {
                    const result = await this.api('delete', { body: { ids } });
                    this.dropListed(ids);
                    this.notify(`Deleted ${result.deleted.toLocaleString()} key${result.deleted === 1 ? '' : 's'}.`);
                },
            });
        },

        confirmDeleteMatching() {
            const pattern = this.pattern;
            const type = this.type;
            this.confirm({
                title: 'Delete the Matching Keys',
                message: `Delete every key in database ${this.db} matching ${pattern}${type ? ` that is a ${(TYPE_NAMES[type] || type).toLowerCase()}` : ''}? This cannot be undone.`,
                phrase: pattern === '*' ? `delete all in database ${this.db}` : 'delete',
                action: 'Delete Matching Keys',
                run: async () => {
                    let cursor = '0';
                    let deleted = 0;

                    do {
                        const step = await this.api('delete-matching', { body: { pattern, type, cursor } });
                        deleted += step.deleted;
                        cursor = step.cursor;
                        this.confirmation.progress = `${deleted.toLocaleString()} deleted so far…`;
                    } while (cursor !== '0');

                    this.notify(`Deleted ${deleted.toLocaleString()} key${deleted === 1 ? '' : 's'}.`);
                    this.current = null;
                    await Promise.all([this.search(), this.refreshDatabases()]);
                },
            });
        },

        // ---- Export / import ---------------------------------------------

        exportSelected(format) {
            this.exportIds(this.selected, format);
        },

        exportIds(ids, format) {
            this.submitExport({ ids: ids.join(','), format });
        },

        exportMatching(format) {
            this.submitExport({ pattern: this.pattern, type: this.type, format });
        },

        /**
         * Exports are posted, with the CSRF token, and answered as a download.
         */
        submitExport({ ids = '', pattern = '', type = '', format }) {
            const form = this.$refs.exportForm;
            form.elements.csrf.value = this.csrf;
            form.elements.ids.value = ids;
            form.elements.pattern.value = pattern;
            form.elements.type.value = type;
            form.elements.format.value = format;
            form.elements.db.value = String(this.db);
            form.submit();
        },

        openImport() {
            this.form = { mode: 'skip' };
            this.importResult = null;
            this.showModal('import', 'Import Keys');
        },

        async importFile() {
            const file = this.$refs.importFile.files[0];

            if (!file) {
                return;
            }

            const mode = this.form.mode;

            // The file is read here and sent a batch of keys at a time: no
            // request carries all of it, each one is short, and the count
            // moves while it runs.
            const result = await this.run(async () => {
                let document = null;

                try {
                    document = JSON.parse(await file.text());
                } catch {
                    throw new Error('This file is not valid JSON.');
                }

                if (!document || document.format !== 'valkey-simply' || !Array.isArray(document.keys)) {
                    throw new Error('This file is not a JSON export of keys.');
                }

                if (Number(document.version || 0) > IMPORT_FORMAT_VERSION) {
                    throw new Error('This export was made by a newer version of this app.');
                }

                const total = { imported: 0, skipped: 0, failed: [], incomplete: document.incomplete === true };

                for (const batch of importBatches(document.keys)) {
                    const part = await this.api('import', { body: { keys: batch, mode } });
                    total.imported += part.imported;
                    total.skipped += part.skipped;
                    total.failed.push(...part.failed);
                    this.importResult = { ...total, done: false };
                }

                return total;
            }, { name: 'import' });

            if (result) {
                this.importResult = { ...result, done: true };
                this.notify(`Imported ${result.imported.toLocaleString()} key${result.imported === 1 ? '' : 's'}.`);

                // An export that ran out of time says so in the file.
                if (result.incomplete) {
                    this.notify('This export was cut short when it was made. Only the keys it holds were imported.', 'error');
                }
            }

            // Whatever was imported before a failure is in the database too.
            if (this.importResult) {
                await Promise.all([this.search(), this.refreshDatabases()]);
            }
        },

        // ---- Server info ---------------------------------------------------

        async openInfo() {
            this.showModal('info', 'Server');
            await this.refreshDatabases();
        },

        // The page's directives are read by Alpine's CSP build, which takes
        // no arrow functions and no globals: anything of that kind is a
        // method here, and the directive only calls it.

        /**
         * The databases the server overview lists: those holding keys, and
         * the one being worked in.
         */
        infoDatabases() {
            return this.info ? this.info.databases.filter((database) => database.keys || database.db === this.db) : [];
        },

        /**
         * Whether a confirmation still waits for its phrase to be typed.
         */
        confirmationLocked() {
            return Boolean(this.confirmation.phrase) && this.form.phrase !== this.confirmation.phrase;
        },

        /**
         * The server and its version, as the account menu and the server
         * dialog name it: Valkey reports a version of its own beside Redis's.
         */
        serverName() {
            const fields = this.info && this.info.available ? this.info.fields : null;

            if (!fields) {
                return '';
            }

            if (fields.valkey_version) {
                return `Valkey ${fields.valkey_version}`;
            }

            return fields.redis_version ? `Redis ${fields.redis_version}` : '';
        },

        keyCount(count) {
            return count ? `${count.toLocaleString()} key${count === 1 ? '' : 's'}` : 'Empty';
        },

        isPreset(preset) {
            return String(this.form.ttl) === String(preset[1]);
        },

        infoRows() {
            if (!this.info || !this.info.available) {
                return [];
            }

            const f = this.info.fields;
            const hits = Number(f.keyspace_hits || 0);
            const misses = Number(f.keyspace_misses || 0);
            const rows = [
                ['Server', f.valkey_version
                    ? `Valkey ${f.valkey_version} (${f.redis_mode || 'standalone'})`
                    : `Redis ${f.redis_version || '?'} (${f.redis_mode || 'standalone'})`],
                ['Uptime', f.uptime_in_seconds ? this.ttlLong(Number(f.uptime_in_seconds) * 1000) : '—'],
                ['Memory Used', f.used_memory_human || '—'],
                ['Peak Memory', f.used_memory_peak_human || '—'],
                ['Memory Limit', Number(f.maxmemory || 0) > 0 ? `${f.maxmemory_human} (${f.maxmemory_policy})` : 'None'],
                ['Fragmentation', f.mem_fragmentation_ratio || '—'],
                ['Clients', f.connected_clients || '0'],
                ['Operations a Second', f.instantaneous_ops_per_sec || '0'],
                ['Hit Rate', hits + misses > 0 ? `${((hits / (hits + misses)) * 100).toFixed(1)}%` : '—'],
                ['Expired Keys', Number(f.expired_keys || 0).toLocaleString()],
                ['Evicted Keys', Number(f.evicted_keys || 0).toLocaleString()],
            ];

            return rows;
        },

        // ---- Modals and notices --------------------------------------------

        showModal(name, title) {
            this.modal = name;
            this.modalTitle = title;
        },

        /**
         * Close the open dialog, unless it is the one whose action is running.
         */
        closeModal() {
            if (this.modalLocked()) {
                return;
            }

            this.modal = null;
            this.confirmation = {};
        },

        /**
         * A confirmed delete or an import cannot be walked away from half way.
         */
        modalLocked() {
            return (this.action === 'confirm' && this.modal === 'confirm') || (this.action === 'import' && this.modal === 'import');
        },

        /**
         * A dialog takes the keyboard when it opens, and gives it back to what
         * opened it when it closes.
         */
        modalChanged(modal, before) {
            if (modal) {
                if (!before) {
                    focusBefore = document.activeElement;
                }

                this.$nextTick(() => this.focusModal());
            } else if (focusBefore) {
                if (focusBefore.isConnected) {
                    focusBefore.focus();
                }

                focusBefore = null;
            }
        },

        /**
         * Put the keyboard in the dialog's first field, or on the dialog when
         * it has none: in the value, when a part of a key that is there
         * already is edited. A touch screen gets the dialog, so that it does
         * not raise its keyboard unasked.
         */
        focusModal() {
            const modal = this.$refs.modal;

            if (!this.modal) {
                return;
            }

            const fields = this.modal === 'item' && this.form.original !== null && this.form.original !== undefined
                ? 'textarea'
                : 'input:not([type="hidden"]):not([type="checkbox"]):not([type="radio"]):not([type="file"]), textarea, select';

            const field = window.matchMedia('(hover: hover)').matches
                ? [...modal.querySelectorAll(fields)].find((element) => element.offsetParent !== null && !element.disabled && !element.readOnly)
                : null;

            (field || modal).focus();

            // A new key's name starts with the site's prefix, which is kept:
            // the name is typed after it. Elsewhere what is there is replaced.
            if (field && field.tagName === 'INPUT' && this.modal === 'create') {
                field.setSelectionRange(field.value.length, field.value.length);
            } else if (field && field.tagName === 'INPUT') {
                field.select();
            }
        },

        /**
         * Tab stays inside the open dialog.
         */
        trapFocus(event) {
            const modal = this.$refs.modal;
            const stops = [...modal.querySelectorAll('button, input:not([type="hidden"]), select, textarea, a[href]')]
                .filter((element) => element.offsetParent !== null && !element.disabled);

            if (stops.length === 0) {
                event.preventDefault();
                return;
            }

            const first = stops[0];
            const last = stops[stops.length - 1];

            if (event.shiftKey && [first, modal].includes(document.activeElement)) {
                event.preventDefault();
                last.focus();
            } else if (!event.shiftKey && document.activeElement === last) {
                event.preventDefault();
                first.focus();
            }
        },

        confirm(options) {
            this.confirmation = { progress: '', ...options };
            this.form = { phrase: '' };
            this.showModal('confirm', options.title || 'Are You Sure?');
        },

        async runConfirmation() {
            const done = await this.run(async () => {
                await this.confirmation.run();

                return true;
            }, { name: 'confirm' });

            if (done) {
                this.closeModal();
            }
        },

        notify(message, kind = 'success') {
            const id = Date.now() + Math.random();
            this.toasts.push({ id, message, kind });
            setTimeout(() => this.dismiss(id), kind === 'error' ? 7000 : 3500);
        },

        dismiss(id) {
            this.toasts = this.toasts.filter((toast) => toast.id !== id);
        },

        fail(error) {
            this.notify(error && error.message ? error.message : String(error), 'error');
        },

        shortcut(event) {
            const typing = ['INPUT', 'TEXTAREA', 'SELECT'].includes(event.target.tagName);

            if (typing || this.modal || event.metaKey || event.ctrlKey || event.altKey) {
                return;
            }

            if (event.key === '/') {
                event.preventDefault();
                this.$refs.search.focus();
            } else if (event.key === 'n') {
                event.preventDefault();
                this.openCreate();
            }
        },

        // ---- Formatting ----------------------------------------------------

        show(value) {
            if (value === undefined || value === null) {
                return '';
            }

            if (isBinary(value)) {
                return '[binary] ' + value.$b64.slice(0, 200) + (value.$b64.length > 200 ? '…' : '');
            }

            const text = String(value);
            return text.length > 500 ? text.slice(0, 500) + '…' : text;
        },

        typeLabel(type) {
            return { string: 'str', hash: 'hash', list: 'list', set: 'set', zset: 'zset', stream: 'strm' }[type] || type;
        },

        typeName(type) {
            return TYPE_NAMES[type] || type;
        },

        /**
         * A key's name in the list. While the list keeps to the site's own
         * prefix, every key starts with it, so the list leaves it out and the
         * part that tells the keys apart has the room.
         */
        keyName(item) {
            const prefix = this.session.prefix;

            if (prefix && this.appliedQuery.startsWith(prefix) && item.label.startsWith(prefix) && item.label.length > prefix.length) {
                return item.label.slice(prefix.length);
            }

            return item.label;
        },

        formatName(format) {
            return FORMAT_NAMES[format] || format;
        },

        isCollection() {
            return Boolean(this.current) && ['hash', 'list', 'set', 'zset', 'stream'].includes(this.current.type);
        },

        /**
         * What the window's main button adds to the open collection.
         */
        addLabel() {
            return { hash: 'Add Field', list: 'Push Value', set: 'Add Member', zset: 'Add Member', stream: 'Add Entry' }[this.current.type] || 'Add';
        },

        isBinaryValue(item) {
            return isBinary(item.value !== undefined ? item.value : item.member);
        },

        lengthLabel(key) {
            const n = key.length.toLocaleString();
            return {
                string: this.bytes(key.length),
                hash: `${n} field${key.length === 1 ? '' : 's'}`,
                list: `${n} element${key.length === 1 ? '' : 's'}`,
                set: `${n} member${key.length === 1 ? '' : 's'}`,
                zset: `${n} member${key.length === 1 ? '' : 's'}`,
                stream: `${n} entr${key.length === 1 ? 'y' : 'ies'}`,
            }[key.type] || '';
        },

        bytes(size) {
            if (size === null || size === undefined) {
                return '—';
            }

            const units = ['B', 'KB', 'MB', 'GB'];
            let value = size;
            let unit = 0;

            while (value >= 1024 && unit < units.length - 1) {
                value /= 1024;
                unit++;
            }

            return `${unit === 0 ? value : value.toFixed(1)} ${units[unit]}`;
        },

        ttlShort(ms) {
            const s = Math.ceil(ms / 1000);

            if (s < 60) return `${s}s`;
            if (s < 3600) return `${Math.floor(s / 60)}m`;
            if (s < 86400) return `${Math.floor(s / 3600)}h`;
            return `${Math.floor(s / 86400)}d`;
        },

        ttlLong(ms) {
            let s = Math.ceil(ms / 1000);
            const parts = [];

            [['d', 86400], ['h', 3600], ['m', 60], ['s', 1]].forEach(([unit, size]) => {
                if (s >= size || (unit === 's' && parts.length === 0)) {
                    parts.push(`${Math.floor(s / size)}${unit}`);
                    s %= size;
                }
            });

            return parts.slice(0, 2).join(' ');
        },
    }));

    // The database crumb in the top bar; reads databases and db from valkeySimply.
    Alpine.data('dbPicker', () => ({
        open: false,
        query: '',
        active: 0,

        matches() {
            const query = this.query.trim().toLowerCase().replace(/^db/, '');
            return query ? this.databases.filter((database) => String(database.db).startsWith(query)) : this.databases;
        },

        toggle() {
            if (this.open) {
                this.close();
                return;
            }

            this.query = '';
            this.active = Math.max(0, this.databases.findIndex((database) => database.db === this.db));
            this.open = true;
            this.$nextTick(() => {
                this.$refs.filter.focus();
                this.scrollToActive();
            });
        },

        close(refocus = false) {
            this.open = false;

            if (refocus) {
                this.$refs.trigger.focus();
            }
        },

        move(step) {
            const count = this.matches().length;

            if (count > 0) {
                this.active = (this.active + step + count) % count;
                this.$nextTick(() => this.scrollToActive());
            }
        },

        scrollToActive() {
            this.$refs.list.children[this.active]?.scrollIntoView({ block: 'nearest' });
        },

        choose(database) {
            if (!database) {
                return;
            }

            this.close(true);

            if (database.db !== this.db) {
                this.db = database.db;
                this.selectDb();
            }
        },
    }));
});
