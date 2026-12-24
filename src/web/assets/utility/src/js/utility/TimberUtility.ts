// Timber log-viewer utility — Plugin Kit v2 web components.
//
// Translates `timber-before/.../TimberUtility.vue` onto `pk-dropdown-menu` / `pk-input` /
// `pk-button` / `pk-icon` / `pk-spinner` + `LogTable` (real HTML table). Endpoints and
// filter/realtime behaviour preserved; Plugin Kit wins on chrome.

import { debounce, get } from 'lodash-es';

import {
    escapeHtml,
    formatNumber,
    getPrettyPathHtml,
    getPrettyPathText,
    getPrettySize,
} from './format.js';
import { LogTable } from './LogTable.js';
import type {
    TimberFilterOption,
    TimberFilterType,
    TimberFilterValues,
    TimberLogEntry,
    TimberLogFile,
    TimberLogInfo,
    TimberPageInfo,
    TimberSettings,
} from './types.js';

const parseJson = <T>(raw: string | null | undefined, fallback: T): T => {
    if (!raw) {
        return fallback;
    }

    try {
        return JSON.parse(raw) as T;
    } catch {
        return fallback;
    }
};

export class TimberUtility {
    private readonly root: HTMLElement;
    private readonly settings: TimberSettings;

    private currentPage = 0;
    private orderBy = 'datetime desc';
    private logFile: string | null = null;
    private searchText = '';
    private search = '';
    private levels: string[] | null = null;
    private categories: string[] | null = null;
    /** Realtime invalidation count for the current file (bodies arrive via HTTP). */
    private pendingUpdates = 0;
    /** Bumped on every fetch so out-of-order responses cannot overwrite newer UI state. */
    private fetchGeneration = 0;

    private proxyLogFiles: TimberLogFile[] = [];
    private logs: TimberLogEntry[] = [];
    private logInfo: TimberLogInfo = {};
    private filterValues: TimberFilterValues = {};
    private pageInfo: TimberPageInfo = {};
    private supportsLevel = true;
    private supportsCategory = true;

    private deleteLoading = '';
    private loading = false;
    private error = false;
    private errorMessage = '';
    private deleteFailed = false;
    /** The open log's own read error, while a delete error is shown over it. */
    private readErrorMessage: string | null = null;
    private pendingLogFile: string | null = null;
    private pendingFilterMenuRebuilds = new Set<TimberFilterType>();

    private wrap!: HTMLElement;
    private fileRow!: HTMLElement;
    private fileWrap!: HTMLElement;
    private fileCombobox!: HTMLElementTagNameMap['pk-combobox'];
    private fileSize!: HTMLElement;
    private filtersRow!: HTMLElement;
    private levelWrap!: HTMLElement;
    private categoryWrap!: HTMLElement;
    private levelMenu!: HTMLElement;
    private categoryMenu!: HTMLElement;
    private searchInput!: HTMLElement;
    private settingsMenu: HTMLElement | null = null;
    private bodyPane!: HTMLElement;
    private logTable: LogTable | null = null;

    private socket: { disconnect: () => void } | null = null;
    private destroyed = false;

    /** Debounced refetch — 800ms like BEFORE (filter toggles + search). */
    private readonly debouncedFetch = debounce(() => {
        void this.fetchLog();
    }, 800);

    private readonly onSearchInput = debounce(() => {
        const search = (this.searchInput as HTMLElement & { value?: string }).value ?? '';

        if (search === this.search) {
            return;
        }

        this.search = search;
        void this.fetchLog();
    }, 800);

    constructor(root: HTMLElement) {
        this.root = root;
        this.settings = parseJson<TimberSettings>(root.getAttribute('data-settings'), {
            logFiles: [],
            limit: 100,
            socketPort: 8085,
            socketToken: '',
            enableRealTimeUpdates: false,
            canDownload: false,
            canDelete: false,
        });
        this.proxyLogFiles = [...(this.settings.logFiles || [])];
    }

    init(): void {
        this.destroyed = false;
        this.buildDom();
        this.bindEvents();
        this.syncFileTrigger();
        this.rebuildFileOptions();
        this.rebuildSettingsMenu();
        this.renderBody();

        if (this.settings.enableRealTimeUpdates) {
            void this.startSocketServer();
        }
    }

    destroy(): void {
        this.destroyed = true;
        this.fetchGeneration += 1;
        this.debouncedFetch.cancel();
        this.onSearchInput.cancel();
        this.socket?.disconnect?.();
        this.logTable?.destroy();
    }

    // -------------------------------------------------------------------------
    // DOM
    // -------------------------------------------------------------------------

    private buildDom(): void {
        this.root.replaceChildren();

        this.wrap = document.createElement('div');
        this.wrap.className = 'ti-wrap';

        const head = document.createElement('div');
        head.className = 'ti-head';

        this.fileRow = document.createElement('div');
        this.fileRow.className = 'ti-file';

        const fileLabel = document.createElement('strong');
        fileLabel.className = 'ti-file-label';
        fileLabel.textContent = Craft.t('timber', 'Log File:');

        this.fileWrap = document.createElement('div');
        this.fileWrap.className = 'ti-file-wrap';

        this.fileCombobox = document.createElement('pk-combobox');
        this.fileCombobox.className = 'ti-file-combobox';
        // Match the name on show. The default also matches the value, which is the server's full path.
        this.fileCombobox.filter = (option, query) => option.getLabel().toLowerCase().includes(query);
        this.fileCombobox.setAttribute('width', 'full');
        this.fileCombobox.setAttribute('placeholder', Craft.t('timber', 'Select a log file'));
        this.fileCombobox.setAttribute('aria-label', Craft.t('timber', 'Log File'));

        this.fileSize = document.createElement('span');
        this.fileSize.slot = 'end';
        this.fileSize.className = 'ti-file-size';
        this.fileCombobox.appendChild(this.fileSize);
        this.fileWrap.appendChild(this.fileCombobox);

        // `icon` on pk-button is a boolean density flag — glyphs go in slot="start".
        const refresh = this.createIconButton({
            icon: 'arrows-rotate',
            label: Craft.t('timber', 'Refresh'),
            className: 'ti-button-refresh',
            compact: false,
        });
        refresh.addEventListener('click', (event) => {
            event.preventDefault();
            if (this.logFile) {
                this.selectLog(this.logFile);
            }
        });

        this.fileRow.append(fileLabel, this.fileWrap, refresh);

        if (this.settings.canDelete || this.settings.canDownload) {
            this.settingsMenu = document.createElement('pk-dropdown-menu');
            this.settingsMenu.className = 'ti-settings-menu';
            this.settingsMenu.setAttribute('placement', 'bottom-end');

            const settingsTrigger = this.createIconButton({
                icon: 'gear',
                label: Craft.t('timber', 'Settings'),
                slot: 'trigger',
                compact: false,
            });
            this.settingsMenu.appendChild(settingsTrigger);
            this.fileRow.appendChild(this.settingsMenu);
        }

        // Filters + search
        this.filtersRow = document.createElement('div');
        this.filtersRow.className = 'ti-header';
        this.filtersRow.hidden = true;

        this.levelWrap = document.createElement('div');
        this.levelWrap.className = 'ti-dropdown-wrap';
        this.levelMenu = this.createFilterMenu('levels', Craft.t('timber', 'Level'));
        this.levelWrap.appendChild(this.levelMenu);

        this.categoryWrap = document.createElement('div');
        this.categoryWrap.className = 'ti-dropdown-wrap';
        this.categoryMenu = this.createFilterMenu('categories', Craft.t('timber', 'Category'));
        this.categoryWrap.appendChild(this.categoryMenu);

        this.searchInput = document.createElement('pk-input');
        this.searchInput.classList.add('ti-search');
        this.searchInput.setAttribute('placeholder', Craft.t('timber', 'Search for log message'));
        this.searchInput.setAttribute('with-clear', '');
        this.searchInput.setAttribute('autocomplete', 'off');

        const searchIcon = document.createElement('pk-icon');
        searchIcon.slot = 'start';
        searchIcon.setAttribute('icon', 'magnifying-glass');

        const searchClearIcon = document.createElement('pk-icon');
        searchClearIcon.slot = 'clear-icon';
        searchClearIcon.setAttribute('icon', 'xmark');

        this.searchInput.append(searchIcon, searchClearIcon);

        this.filtersRow.append(this.levelWrap, this.categoryWrap, this.searchInput);

        head.append(this.fileRow, this.filtersRow);

        this.bodyPane = document.createElement('div');
        this.bodyPane.className = 'ti-body';

        this.wrap.append(head, this.bodyPane);
        this.root.appendChild(this.wrap);
    }

    private createFilterMenu(type: TimberFilterType, label: string): HTMLElement {
        const menu = document.createElement('pk-dropdown-menu');
        menu.className = `ti-filter-menu ti-filter-menu-${type}`;
        menu.setAttribute('placement', 'bottom-start');
        menu.dataset.filterType = type;
        menu.addEventListener('pk-select', (event) => {
            const detail = (event as CustomEvent<{ value?: string }>).detail;

            // Keep checkbox menus open while Plugin Kit owns roving focus, typeahead,
            // and Enter/Space activation for the native dropdown items.
            event.preventDefault();

            // Only the “Select all” item has no value.
            if (detail?.value) {
                this.toggleFilterOption(type, detail.value);
            } else {
                this.filterSelectAll(type);
            }
        });

        const trigger = document.createElement('button');
        trigger.type = 'button';
        trigger.slot = 'trigger';
        trigger.className = 'ti-dropdown';
        trigger.innerHTML = `<span>${escapeHtml(label)}</span><pk-icon icon="chevron-down"></pk-icon>`;
        menu.appendChild(trigger);

        return menu;
    }

    private toggleFilterOption(type: TimberFilterType, value: string): void {
        const selected = this.selectedFilters(type);
        const index = selected.indexOf(value);

        if (index === -1) {
            selected.push(value);
        } else {
            selected.splice(index, 1);
        }

        // A search can hide values that are unticked, so ticking all those on show isn't always everything.
        this[type] = this.allValues(type).every((item) => selected.includes(item)) ? null : selected;
        this.syncFilterMenuSelections(type);
        this.debouncedFetch();
    }

    /** Icon-only pk-button — `icon` is density, glyph lives in slot="start". */
    private createIconButton(options: {
        icon: string;
        label: string;
        size?: string;
        variant?: string;
        className?: string;
        slot?: string;
        compact?: boolean;
    }): HTMLElement {
        const button = document.createElement('pk-button');
        button.setAttribute('variant', options.variant ?? 'transparent');
        button.setAttribute('size', options.size ?? (options.compact === false ? 'default' : 'sm'));
        button.toggleAttribute('icon', options.compact ?? true);
        button.setAttribute('aria-label', options.label);

        if (options.slot) {
            button.slot = options.slot;
        }

        if (options.className) {
            button.className = options.className;
        }

        const glyph = document.createElement('pk-icon');
        glyph.slot = 'start';
        glyph.setAttribute('icon', options.icon);
        button.appendChild(glyph);

        return button;
    }

    private bindEvents(): void {
        this.searchInput.addEventListener('input', () => {
            this.searchText = (this.searchInput as HTMLElement & { value?: string }).value ?? '';
            this.onSearchInput();
        });

        // with-clear also emits `input`; cancel debounce so clear refetches immediately (BEFORE).
        this.searchInput.addEventListener('pk-clear', () => {
            this.onSearchInput.cancel();
            this.searchText = '';
            this.search = '';
            void this.fetchLog();
        });

        this.levelMenu.addEventListener('pk-after-hide', () => {
            this.flushFilterMenuRebuild('levels');
        });
        this.categoryMenu.addEventListener('pk-after-hide', () => {
            this.flushFilterMenuRebuild('categories');
        });

        this.fileCombobox.addEventListener('pk-change', (event) => {
            const detail = (event as CustomEvent).detail as { value?: string } | undefined;
            const value = detail?.value;

            // The combobox empties its value when it closes with no text, even if an option was picked.
            // The log is still open, so name it again.
            if (!value) {
                this.syncFileTrigger();
            }
        });

        // Let Plugin Kit finish its hide animation before replacing menu items and
        // rendering the loading state; mutating the open popup made the close stutter.
        this.fileCombobox.addEventListener('pk-option-select', (event) => {
            this.pendingLogFile = (event as CustomEvent<{ value: string }>).detail.value;
        });

        this.fileCombobox.addEventListener('pk-after-hide', () => {
            if (!this.pendingLogFile) {
                return;
            }

            const file = this.pendingLogFile;
            this.pendingLogFile = null;
            this.selectLog(file);
        });

        if (this.settingsMenu) {
            this.settingsMenu.addEventListener('pk-select', (event) => {
                const detail = (event as CustomEvent).detail as { value?: string } | undefined;
                const value = detail?.value;

                if (value === 'download' && this.logFile) {
                    this.downloadLog(this.logFile);
                } else if (value === 'delete' && this.logFile) {
                    void this.deleteLog(this.logFile);
                } else if (value === 'download-all') {
                    this.downloadAllLogs();
                } else if (value === 'delete-all') {
                    this.deleteAllLogs();
                }
            });
        }
    }

    // -------------------------------------------------------------------------
    // File / settings menus
    // -------------------------------------------------------------------------

    private syncFileTrigger(): void {
        const info = this.logFileInfo();

        this.fileCombobox.value = this.logFile ?? '';
        this.fileSize.textContent = info.size ? getPrettySize(info.size) : '';
        this.fileSize.hidden = !info.size;

        this.settingsMenu?.querySelectorAll('[data-single-log-action]').forEach((item) => {
            const cannotDelete = item.hasAttribute('data-delete-log-action')
                && !this.proxyLogFiles.some((file) => file.path === this.logFile && file.deletable);
            item.toggleAttribute('disabled', !this.logFile || this.deleteLoading === this.logFile || cannotDelete);
        });

        this.filtersRow.hidden = !this.logFile;
        this.fileRow.querySelector('.ti-button-refresh')?.toggleAttribute('hidden', !this.logFile);
    }

    private logFileInfo(): { path: string; size: number | '' } {
        if (!this.logFile) {
            return { path: '', size: '' };
        }

        const found = this.proxyLogFiles.find((item) => item.path === this.logFile);

        return {
            path: found?.path ?? '',
            size: found?.size ?? '',
        };
    }

    private rebuildFileOptions(): void {
        this.fileCombobox.querySelectorAll(':scope > pk-option').forEach((option) => option.remove());
        // With files to list, the picker is only ever empty because of its search.
        this.fileCombobox.setAttribute('empty-message', this.proxyLogFiles.length
            ? Craft.t('timber', 'No log files match')
            : Craft.t('timber', 'No log files available'));

        for (const item of this.proxyLogFiles) {
            const row = document.createElement('pk-option') as HTMLElement & {
                value: string;
                label: string;
                selected: boolean;
            };
            row.value = item.path;
            row.label = getPrettyPathText(item.path, this.settings.logDirectory);
            row.selected = this.logFile === item.path;

            const name = document.createElement('span');
            name.className = 'ti-file-name';
            name.innerHTML = getPrettyPathHtml(item.path, this.settings.logDirectory);

            const content = document.createElement('span');
            content.className = 'ti-file-option-content';

            const size = document.createElement('span');
            size.className = 'ti-file-menu-meta';

            const sizeText = document.createElement('span');
            sizeText.className = 'ti-file-size';
            sizeText.textContent = getPrettySize(item.size);
            size.appendChild(sizeText);

            if (this.settings.canDownload) {
                const download = this.createIconButton({
                    icon: 'download',
                    label: Craft.t('timber', 'Download'),
                    size: 'none',
                    variant: 'none',
                    className: 'ti-file-download',
                });
                download.addEventListener('click', (event) => {
                    event.preventDefault();
                    event.stopPropagation();
                    this.downloadLog(item.path);
                });
                size.appendChild(download);
            }

            if (this.settings.canDelete && item.deletable) {
                const del = this.createIconButton({
                    icon: 'xmark',
                    label: Craft.t('timber', 'Delete'),
                    size: 'none',
                    variant: 'none',
                    className: 'ti-file-delete',
                });

                if (this.deleteLoading === item.path) {
                    del.setAttribute('loading', '');
                }

                del.addEventListener('click', (event) => {
                    event.preventDefault();
                    event.stopPropagation();
                    void this.deleteLog(item.path);
                });
                size.appendChild(del);
            }

            content.append(name, size);
            row.appendChild(content);
            this.fileCombobox.appendChild(row);
        }
    }

    private rebuildSettingsMenu(): void {
        if (!this.settingsMenu) {
            return;
        }

        const trigger = this.settingsMenu.querySelector('[slot="trigger"]');
        this.settingsMenu.replaceChildren();

        if (trigger) {
            this.settingsMenu.appendChild(trigger);
        }

        if (this.settings.canDownload) {
            const download = document.createElement('pk-dropdown-item');
            download.value = 'download';
            download.setAttribute('data-single-log-action', '');
            download.toggleAttribute('disabled', !this.logFile);
            download.innerHTML = `<pk-icon slot="start" icon="download"></pk-icon>${escapeHtml(Craft.t('timber', 'Download selected log'))}`;
            this.settingsMenu.appendChild(download);

            const downloadAll = document.createElement('pk-dropdown-item');
            downloadAll.value = 'download-all';
            downloadAll.innerHTML = `<pk-icon slot="start" icon="download"></pk-icon>${escapeHtml(Craft.t('timber', 'Download all logs'))}`;
            this.settingsMenu.appendChild(downloadAll);
        }

        if (this.settings.canDelete && this.settings.canDownload) {
            this.settingsMenu.appendChild(document.createElement('pk-dropdown-separator'));
        }

        if (this.settings.canDelete) {
            const del = document.createElement('pk-dropdown-item');
            del.value = 'delete';
            del.setAttribute('data-single-log-action', '');
            del.setAttribute('data-delete-log-action', '');
            del.setAttribute('destructive', '');
            del.toggleAttribute('disabled', !this.proxyLogFiles.some((file) => file.path === this.logFile && file.deletable));
            del.innerHTML = `<pk-icon slot="start" icon="xmark"></pk-icon>${escapeHtml(Craft.t('timber', 'Delete selected log'))}`;
            this.settingsMenu.appendChild(del);

            const deleteAll = document.createElement('pk-dropdown-item');
            deleteAll.value = 'delete-all';
            deleteAll.setAttribute('destructive', '');
            deleteAll.innerHTML = `<pk-icon slot="start" icon="xmark"></pk-icon>${escapeHtml(Craft.t('timber', 'Delete all logs'))}`;
            this.settingsMenu.appendChild(deleteAll);
        }
    }

    // -------------------------------------------------------------------------
    // Filters
    // -------------------------------------------------------------------------

    private filterInfo(type: TimberFilterType): TimberFilterOption[] {
        const bag = this.logInfo[type];

        if (!bag) {
            return [];
        }

        return Object.keys(bag).map((item) => {
            const label = type === 'levels'
                ? item.charAt(0).toUpperCase() + item.slice(1).toLowerCase()
                : item;

            return {
                label,
                class: item.toLowerCase(),
                value: item,
                count: formatNumber(bag[item]),
            };
        });
    }

    /** Values in the whole file, not only those left by the current search. */
    private allValues(type: TimberFilterType): string[] {
        return [...new Set([...(this.filterValues[type] ?? []), ...Object.keys(this.logInfo[type] ?? {})])];
    }

    /** Null means all values, including raw entries and values appearing in later updates. */
    private selectedFilters(type: TimberFilterType): string[] {
        return [...(this[type] ?? this.allValues(type))];
    }

    private allVisibleFiltersSelected(type: TimberFilterType, selected = this.selectedFilters(type)): boolean {
        const options = this.filterInfo(type);

        return options.length > 0 && options.every((option) => selected.includes(option.value));
    }

    private filterSelectText(type: TimberFilterType): string {
        if (!this.allVisibleFiltersSelected(type)) {
            return Craft.t('timber', 'Select all');
        }

        return Craft.t('timber', 'Deselect all');
    }

    private rebuildFilterMenu(type: TimberFilterType): void {
        const menu = type === 'levels' ? this.levelMenu : this.categoryMenu;
        const label = type === 'levels' ? Craft.t('timber', 'Level') : Craft.t('timber', 'Category');
        const trigger = menu.querySelector('[slot="trigger"]');

        menu.replaceChildren();

        if (trigger) {
            menu.appendChild(trigger);
        }

        const options = this.filterInfo(type);

        if (!options.length) {
            const empty = document.createElement('div');
            empty.className = 'ti-filter-empty';
            empty.textContent = Craft.t('timber', 'There are no filters to display because no entries have been found.');
            menu.appendChild(empty);
            return;
        }

        // A menu item, because the menu's arrow keys skip anything else and Tab closes it.
        const header = document.createElement('pk-dropdown-item');
        header.className = 'ti-filter-header';

        const headerLabel = document.createElement('span');
        headerLabel.className = 'ti-filter-header-label';
        // BEFORE hardcoded 'Level' on the category menu — fixed here.
        // Shown by CSS, because the menu's typeahead would match real text before any option.
        headerLabel.dataset.text = label;

        const selectAll = document.createElement('span');
        selectAll.slot = 'details';
        selectAll.className = 'ti-filter-header-button';

        header.append(headerLabel, selectAll);
        menu.appendChild(header);
        this.syncFilterHeader(type);

        for (const option of options) {
            // Use the Kit item as the single hit target so its roving focus, typeahead,
            // and Enter/Space handling remain intact. The leading checkbox stays visual-only.
            const row = document.createElement('pk-dropdown-item') as HTMLElement & {
                value: string;
                updateComplete: Promise<boolean>;
            };
            row.className = 'ti-filter-row';
            row.value = option.value;
            row.dataset.value = option.value;

            const checkbox = document.createElement('span');
            checkbox.className = 'ti-filter-checkbox';
            checkbox.setAttribute('aria-hidden', 'true');
            checkbox.innerHTML = '<pk-icon icon="check"></pk-icon>';

            const content = document.createElement('span');
            content.className = 'ti-filter-row-content';

            const optionLabel = document.createElement('span');
            if (type === 'levels') {
                optionLabel.className = `log-label log-level-${option.class}`;
            } else {
                optionLabel.className = 'ti-filter-label';
            }
            optionLabel.textContent = option.label;

            const count = document.createElement('span');
            count.slot = 'details';
            count.className = 'log-count';
            count.textContent = option.count;

            content.append(checkbox, optionLabel);
            row.append(content, count);
            menu.appendChild(row);

            // `pk-dropdown-item` supplies the keyboard contract while the custom leading
            // checkbox supplies the visual treatment, so expose the matching ARIA state.
            row.classList.toggle('is-checked', this.selectedFilters(type).includes(option.value));
            const syncAria = (): void => {
                row.setAttribute('role', 'menuitemcheckbox');
                row.setAttribute('aria-label', `${option.label} ${option.count}`);
                row.setAttribute('aria-checked', this.selectedFilters(type).includes(option.value) ? 'true' : 'false');
                row.removeAttribute('aria-expanded');
            };
            syncAria();
            void row.updateComplete.then(() => {
                // The item's initial Lit update restores its default menuitem role.
                syncAria();
            });
        }
    }

    private syncFilterHeader(type: TimberFilterType): void {
        const menu = type === 'levels' ? this.levelMenu : this.categoryMenu;
        const header = menu.querySelector('.ti-filter-header');
        const button = header?.querySelector<HTMLElement>('.ti-filter-header-button');

        if (header && button) {
            button.dataset.text = this.filterSelectText(type);
            header.setAttribute('aria-label', this.filterSelectText(type));
        }
    }

    /**
     * Replacing an open popup's children makes its Floating UI surface briefly collapse
     * and remeasure. Keep the locally toggled checks live, but defer fresh counts/options
     * until the menu has completed its close transition.
     */
    private scheduleFilterMenuRebuild(type: TimberFilterType): void {
        const menu = type === 'levels' ? this.levelMenu : this.categoryMenu;

        if ((menu as HTMLElement & { open?: boolean }).open) {
            this.pendingFilterMenuRebuilds.add(type);
            this.syncFilterMenuSelections(type);
            return;
        }

        this.pendingFilterMenuRebuilds.delete(type);
        this.rebuildFilterMenu(type);
    }

    private flushFilterMenuRebuild(type: TimberFilterType): void {
        if (!this.pendingFilterMenuRebuilds.delete(type)) {
            return;
        }

        this.rebuildFilterMenu(type);
    }

    private syncFilterMenuSelections(type: TimberFilterType): void {
        const menu = type === 'levels' ? this.levelMenu : this.categoryMenu;

        for (const row of menu.querySelectorAll<HTMLElement>('.ti-filter-row')) {
            const checked = this.selectedFilters(type).includes(row.dataset.value ?? '');
            row.classList.toggle('is-checked', checked);
            row.setAttribute('aria-checked', checked ? 'true' : 'false');
        }

        this.syncFilterHeader(type);
    }

    private filterSelectAll(type: TimberFilterType): void {
        const action = this.allVisibleFiltersSelected(type) ? 'remove' : 'add';

        if (action === 'add') {
            this[type] = null;
        } else {
            this[type] = [];
        }

        this.syncFilterMenuSelections(type);
        void this.fetchLog();
    }

    private syncFilterVisibility(): void {
        this.levelWrap.hidden = !this.supportsLevel;
        this.categoryWrap.hidden = !this.supportsCategory;
    }

    // -------------------------------------------------------------------------
    // Body / table
    // -------------------------------------------------------------------------

    private renderBody(): void {
        this.bodyPane.replaceChildren();
        this.logTable = null;

        if (this.loading) {
            const pane = document.createElement('div');
            pane.className = 'timber-loading-pane';
            const spinner = document.createElement('pk-spinner');
            spinner.setAttribute('centered', '');
            pane.appendChild(spinner);
            this.bodyPane.appendChild(pane);
            return;
        }

        if (this.error) {
            const pane = document.createElement('div');
            pane.className = 'timber-error-pane error';
            const content = document.createElement('div');
            content.className = 'timber-error-content';
            content.innerHTML = `<pk-icon icon="triangle-exclamation"></pk-icon><span class="error">${this.errorMessage}</span>`;
            pane.appendChild(content);
            this.bodyPane.appendChild(pane);
            return;
        }

        if (!this.logFile) {
            this.bodyPane.appendChild(this.emptyPane(Craft.t('timber', 'Select a log file to view')));
            return;
        }

        if (!this.logs.length) {
            this.bodyPane.appendChild(this.noEntriesPane());
            if (this.pendingUpdates) {
                const updates = document.createElement('button');
                updates.type = 'button';
                updates.className = 'ti-updates-banner-btn';
                updates.textContent = Craft.t('timber', 'Log file updated, click to reload');
                updates.addEventListener('click', () => this.fetchNewLogs());
                this.bodyPane.appendChild(updates);
            }
            return;
        }

        const tableHost = document.createElement('div');
        tableHost.className = 'timber-table';
        this.bodyPane.appendChild(tableHost);

        this.logTable = new LogTable(tableHost, {
            onOrderBy: (orderBy) => {
                this.orderBy = orderBy;
                void this.fetchLog();
            },
            onPaginate: (direction) => {
                this.paginate(direction);
            },
            onFetchUpdates: () => {
                this.fetchNewLogs();
            },
        });

        this.syncLogTable();
    }

    private emptyPane(text: string): HTMLElement {
        const pane = document.createElement('div');
        pane.className = 'timber-loading-pane';
        const span = document.createElement('span');
        span.className = 'ti-empty-text';
        span.textContent = text;
        pane.appendChild(span);
        return pane;
    }

    /** Search text or a narrowed level/category selection. Null facets mean unrestricted. */
    private hasActiveFilters(): boolean {
        return this.search !== '' || this.levels !== null || this.categories !== null;
    }

    /** An empty file and filters that match nothing need different next steps. */
    private noEntriesPane(): HTMLElement {
        const pane = document.createElement('div');
        pane.className = 'timber-loading-pane';

        const panel = document.createElement('pk-state-panel');
        panel.className = 'ti-state-panel';

        if (this.hasActiveFilters()) {
            panel.setAttribute('icon', 'magnifying-glass');
            panel.setAttribute('heading', Craft.t('timber', 'No log entries match'));
            panel.append(Craft.t('timber', 'Try a different search or filter, or clear them to see every entry.'));

            const clear = document.createElement('pk-button');
            clear.slot = 'actions';
            clear.className = 'ti-clear-filters';
            clear.textContent = Craft.t('timber', 'Clear filters');
            clear.addEventListener('click', (event) => {
                event.preventDefault();
                this.clearFilters();
            });
            panel.appendChild(clear);
        } else {
            panel.setAttribute('heading', Craft.t('timber', 'No log entries yet'));
            panel.append(Craft.t('timber', 'Entries show here as soon as something is written to this file.'));
        }

        pane.appendChild(panel);
        return pane;
    }

    private clearFilters(): void {
        this.debouncedFetch.cancel();
        this.onSearchInput.cancel();
        (this.searchInput as HTMLElement & { value?: string }).value = '';
        this.searchText = '';
        this.search = '';
        this.levels = null;
        this.categories = null;
        this.syncFilterMenuSelections('levels');
        this.syncFilterMenuSelections('categories');
        void this.fetchLog();
    }

    private syncLogTable(): void {
        this.logTable?.update({
            logs: this.logs,
            searchText: this.search,
            orderBy: this.orderBy,
            pageInfo: this.pageInfo,
            supportsLevel: this.supportsLevel,
            supportsCategory: this.supportsCategory,
            pendingUpdates: this.pendingUpdates,
        });
    }

    // -------------------------------------------------------------------------
    // Actions
    // -------------------------------------------------------------------------

    private selectLog(file: string): void {
        this.logs = [];
        this.logFile = file;
        this.levels = null;
        this.categories = null;
        this.pendingUpdates = 0;
        this.fetchGeneration += 1;
        this.syncFileTrigger();
        this.rebuildFileOptions();
        void this.fetchLog();
    }

    private paginate(direction: 'prev' | 'next'): void {
        if (direction === 'next') {
            this.currentPage += 1;
        } else {
            this.currentPage -= 1;
        }

        void this.fetchLog(false);
    }

    private fetchNewLogs(): void {
        // Socket only signals that the file changed — reload through authorized HTTP.
        this.pendingUpdates = 0;
        this.orderBy = 'datetime desc';
        void this.fetchLog();
    }

    private clearSelectedLog(): void {
        // A deleted selection must not be restored by a late read or queued filter.
        this.fetchGeneration += 1;
        this.debouncedFetch.cancel();
        this.onSearchInput.cancel();
        this.logFile = null;
        this.pendingLogFile = null;
        this.logs = [];
        this.logInfo = {};
        this.filterValues = {};
        this.pageInfo = {};
        this.levels = null;
        this.categories = null;
        this.pendingUpdates = 0;
        this.loading = false;
        this.error = false;
        this.errorMessage = '';
        this.deleteFailed = false;
    }

    private showDeleteError(error: unknown): void {
        if (!this.deleteFailed) {
            this.readErrorMessage = this.error ? this.errorMessage : null;
        }

        this.deleteFailed = true;
        this.error = true;
        this.errorMessage = escapeHtml(String(get(error, 'response.data.message') ?? error));
    }

    /** A successful retry clears the last delete error, but not a read error the open log already had. */
    private clearDeleteError(): void {
        if (!this.deleteFailed) {
            return;
        }

        this.deleteFailed = false;
        this.error = this.readErrorMessage !== null;
        this.errorMessage = this.readErrorMessage ?? '';
    }

    private async deleteLog(file: string): Promise<void> {
        if (!confirm(Craft.t('timber', 'Are you sure you want to permanently delete this log file?'))) {
            return;
        }

        this.deleteLoading = file;
        this.syncFileTrigger();
        this.rebuildFileOptions();

        try {
            const response = await Craft.sendActionRequest('POST', 'timber/logs/delete', { data: { file } });

            if (!response.data.success) {
                throw new Error(response.data.message ?? response.data);
            }

            this.proxyLogFiles = this.proxyLogFiles.filter((item) => item.path !== file);

            if (file === this.logFile) {
                this.clearSelectedLog();
            }

            this.clearDeleteError();
            this.syncFileTrigger();
            this.rebuildFileOptions();
            this.renderBody();
        } catch (error) {
            this.showDeleteError(error);
            this.renderBody();
        } finally {
            this.deleteLoading = '';
            this.syncFileTrigger();
            this.rebuildFileOptions();
        }
    }

    private async deleteAllLogs(): Promise<void> {
        if (!confirm(Craft.t('timber', 'Are you sure you want to permanently delete all log files?'))) {
            return;
        }

        if (this.settingsMenu) {
            (this.settingsMenu as HTMLElement & { open?: boolean }).open = false;
        }

        try {
            const response = await Craft.sendActionRequest('POST', 'timber/logs/delete-all', {});

            if (!response.data.success) {
                throw new Error(response.data.message ?? response.data);
            }

            const deleted = response.data.deleted;

            if (!Array.isArray(deleted)) {
                throw new Error(Craft.t('timber', 'Unable to confirm which log files were deleted.'));
            }

            this.proxyLogFiles = this.proxyLogFiles.filter((item) => !deleted.includes(item.path));

            if (this.logFile && deleted.includes(this.logFile)) {
                this.clearSelectedLog();
            }

            this.clearDeleteError();
            this.syncFileTrigger();
            this.rebuildFileOptions();
            this.renderBody();
        } catch (error) {
            const deleted = get(error, 'response.data.deleted');

            if (Array.isArray(deleted)) {
                this.proxyLogFiles = this.proxyLogFiles.filter((item) => !deleted.includes(item.path));

                if (deleted.includes(this.logFile)) {
                    this.clearSelectedLog();
                }

                this.syncFileTrigger();
                this.rebuildFileOptions();
            }

            this.showDeleteError(error);
            this.renderBody();
        }
    }

    private downloadLog(file: string): void {
        const $form = Craft.createForm().appendTo(Garnish.$bod);
        $form.append(Craft.getCsrfInput());
        $('<input/>', { type: 'hidden', name: 'action', value: 'timber/logs/download' }).appendTo($form);
        $('<input/>', { type: 'hidden', name: 'file', value: file }).appendTo($form);
        $('<input/>', { type: 'submit', value: 'Submit' }).appendTo($form);
        $form.submit();
        $form.remove();
    }

    private downloadAllLogs(): void {
        const $form = Craft.createForm().appendTo(Garnish.$bod);
        $form.append(Craft.getCsrfInput());
        $('<input/>', { type: 'hidden', name: 'action', value: 'timber/logs/download-all' }).appendTo($form);
        $('<input/>', { type: 'submit', value: 'Submit' }).appendTo($form);
        $form.submit();
        $form.remove();

        if (this.settingsMenu) {
            (this.settingsMenu as HTMLElement & { open?: boolean }).open = false;
        }
    }

    private async startSocketServer(): Promise<void> {
        const { RealtimeConnection } = await import('./RealtimeConnection.js');

        if (this.destroyed || !this.settings.enableRealTimeUpdates) {
            return;
        }

        this.socket = new RealtimeConnection(this.settings.socketPort, this.settings.socketToken, (id) => {
            if (this.proxyLogFiles.some((file) => file.path === this.logFile && file.id === id)) {
                // A notification can represent multiple entries or truncation, not a count.
                this.pendingUpdates = 1;
                if (this.logTable) {
                    this.syncLogTable();
                } else if (!this.loading && !this.error) {
                    this.renderBody();
                }
            }
        });
    }

    private async fetchLog(resetPage = true): Promise<void> {
        if (this.destroyed || !this.logFile) {
            return;
        }

        this.error = false;
        this.loading = true;
        this.errorMessage = '';
        this.deleteFailed = false;
        this.renderBody();

        // Most updates shrink the result set — reset page unless paginating.
        if (resetPage) {
            this.currentPage = 0;
        }

        // Keep explicit selections through empty searches; null alone means unrestricted.
        const categories = this.categories;
        const levels = this.levels;

        const data = {
            file: this.logFile,
            limit: this.settings.limit,
            page: this.currentPage,
            search: this.search,
            orderBy: this.orderBy,
            levels,
            categories,
        };

        const generation = ++this.fetchGeneration;

        try {
            const response = await Craft.sendActionRequest('POST', 'timber/logs', { data });

            // Drop stale responses after file/filter/page churn.
            if (generation !== this.fetchGeneration) {
                return;
            }

            if (!response.data.logs) {
                throw new Error(response.data.message ?? response.data);
            }

            this.logs = response.data.logs as TimberLogEntry[];
            this.logInfo = (response.data.info || {}) as TimberLogInfo;
            this.filterValues = (response.data.filterOptions || {}) as TimberFilterValues;
            this.pageInfo = (response.data.pagination || {}) as TimberPageInfo;
            this.supportsLevel = Boolean(response.data.supportsLevel);
            this.supportsCategory = Boolean(response.data.supportsCategory);

            // The file can shrink between pages. Show its last page instead of calling it empty.
            if (!this.logs.length && this.currentPage > 0 && this.pageInfo.totalCount) {
                this.currentPage = Math.min(this.currentPage, Math.ceil(this.pageInfo.totalCount / this.settings.limit)) - 1;
                await this.fetchLog(false);
                return;
            }

            // A sort kept from another log can use a column this one doesn't have, which would leave it oldest first.
            if (this.logs.length
                && ((!this.supportsLevel && this.orderBy.startsWith('level'))
                    || (!this.supportsCategory && this.orderBy.startsWith('category')))) {
                this.orderBy = 'datetime desc';
                await this.fetchLog(false);
                return;
            }

            this.syncFilterVisibility();
            this.scheduleFilterMenuRebuild('levels');
            this.scheduleFilterMenuRebuild('categories');
        } catch (error) {
            if (generation !== this.fetchGeneration) {
                return;
            }

            this.error = true;
            this.errorMessage = escapeHtml(String(get(error, 'response.data.message') ?? error));
            this.deleteFailed = false;

            const errorDetail = get(error, 'response.data.error');
            const file1 = get(error, 'response.data.file');
            const line1 = get(error, 'response.data.line');
            const file2 = get(error, 'response.data.trace.0.file');
            const line2 = get(error, 'response.data.trace.0.line');

            if (errorDetail) {
                this.errorMessage += `<br><br><small>${escapeHtml(String(errorDetail))}</small><br><small>${escapeHtml(String(file1))}:${escapeHtml(String(line1))}</small><br><small>${escapeHtml(String(file2))}:${escapeHtml(String(line2))}</small>`;
            }
        } finally {
            if (generation === this.fetchGeneration) {
                this.loading = false;
                this.renderBody();
            }
        }
    }
}
