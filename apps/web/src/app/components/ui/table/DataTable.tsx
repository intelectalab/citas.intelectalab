'use client';

import { useEffect, useMemo, useRef, useState, ReactNode } from 'react';
import {
  Search,
  ArrowUpDown,
  Plus,
  Lock,
  ChevronDown,
  ArrowUp,
  ArrowDown,
  Columns3,
  Table2,
  SlidersHorizontal,
  ChevronLeft,
  ChevronRight,
  X,
} from 'lucide-react';
import { motion, AnimatePresence } from 'framer-motion';
import styles from './DataTable.module.css';
import Select from '@/app/components/common/Select';
import DateFilter from './DateFilter';
import { PAGE_SIZE } from '@/app/components/common/Pager';

const ROW_OPTIONS = [6, 10, 25, 50, 100];
import { dateRangeOf, describeDateFilter, inDateRange, type DateFilterValue, type DateRange } from './dateFilters';
import ExportMenu from './ExportMenu';
import ScreenJump from './ScreenJump';
import type { ExportColumn } from './exportTable';
import type { ServerPaging } from './useServerList';
import { useAuth } from '@/hooks/useAuth';
import { noPermission } from '@/app/components/common/Can';
import { useReadOnly } from '@/hooks/useReadOnly';

export type { ExportColumn } from './exportTable';
export type { ServerPaging, ServerQuery } from './useServerList';

export type FilterType = 'select' | 'date' | 'daterange' | 'text';

export interface Column<T> {
  header: string;
  accessorKey?: keyof T;
  cell?: (item: T) => ReactNode;
  className?: string;
  sortId?: string;
}

export interface FilterOption {
  label: string;
  value: string | number;
}

export interface FilterConfig {
  id: string;
  label: string;
  type: FilterType;
  options?: FilterOption[];
}

export interface DateFilterConfig<T> {
  id: string;
  label: string;
  value: (item: T) => string | null | undefined;
  end?: (item: T) => string | null | undefined;
  future?: boolean;
  onRange?: (range: DateRange | null) => void;
  clearOnTab?: boolean;
}

export interface SortOption<T> {
  id: string;
  label: string;
  type?: 'text' | 'number' | 'date';
  value: (item: T) => string | number | null | undefined;
}

const SORT_DIRECTIONS: Record<'text' | 'number' | 'date', { first: 'asc' | 'desc'; asc: string; desc: string }> = {
  text: { first: 'asc', asc: 'A → Z', desc: 'Z → A' },
  number: { first: 'desc', asc: 'Menor primero', desc: 'Mayor primero' },
  date: { first: 'desc', asc: 'Más antiguo', desc: 'Más reciente' },
};

export interface TabOption {
  id: string;
  label: string;
  count?: number;
}

export interface MetricCardItem {
  title: string;
  value: string | number;
  icon?: ReactNode;
  onClick?: () => void;
  borderColorClass?: string;
  iconColorClass?: string;
  hint?: string;
}

const SINGULAR_WORDS: Record<string, string> = {
  automatizaciones: 'automatización',
  sesiones: 'sesión',
  acciones: 'acción',
  ejecuciones: 'ejecución',
  órdenes: 'orden',
};

export function singularLabel(label: string): string {
  return label.split(' ').map((word) => {
    const lower = word.toLowerCase();
    if (SINGULAR_WORDS[lower]) return SINGULAR_WORDS[lower];
    if (/[lnrd]es$/i.test(word)) return word.slice(0, -2);
    if (/s$/i.test(word)) return word.slice(0, -1);
    return word;
  }).join(' ');
}

interface SavedTable {
  sortId?: string;
  sortDir?: 'asc' | 'desc';
  thenId?: string;
  thenDir?: 'asc' | 'desc';
  dates?: Record<string, DateFilterValue | null>;
  filters?: Record<string, any>;
  search?: string;
  page?: number;
  sig?: string;
}

const plain = (text: string) => text.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().trim();

function readSaved(key: string): SavedTable {
  if (typeof window === 'undefined') return {};
  try {
    return JSON.parse(sessionStorage.getItem(key) || '{}') as SavedTable;
  } catch {
    return {};
  }
}

interface DataTableProps<T> {
  title: string;
  primaryActionLabel?: string;
  onPrimaryAction?: () => void;
  primaryActionBlocked?: string;
  primaryPermission?: string;
  allowWhenReadOnly?: boolean;
  headerActions?: ReactNode;
  selectionActions?: (rows: T[], clear: () => void) => ReactNode;
  tabs?: TabOption[];
  activeTab?: string;
  onTabChange?: (tabId: string) => void;
  searchTerm?: string;
  onSearchChange?: (term: string) => void;
  filterChips?: string[];

  filterConfigs?: FilterConfig[];
  filterValues?: Record<string, any>;
  onFilterChange?: (filterId: string, value: any) => void;
  extraFilterCount?: number;
  onClearFilters?: () => void;
  dateFilters?: DateFilterConfig<T>[];
  initialDateValues?: Record<string, DateFilterValue | null>;
  initialFiltersOpen?: boolean;
  sortOptions?: SortOption<T>[];

  columns: Column<T>[];
  data: T[];
  getItemKey: (item: T) => string | number;
  entityLabel?: string;
  
  metricCards?: MetricCardItem[];
  pageSize?: number;

  exportColumns?: ExportColumn<T>[];
  exportTitle?: string;
  exportScreen?: string;
  exportPermission?: string;
  exportFilters?: string[];
  exportNotice?: string;
  boardView?: (rows: T[]) => ReactNode;
  view?: 'table' | 'board';
  onViewChange?: (view: 'table' | 'board') => void;
  server?: ServerPaging<T>;
  fresh?: { count: number; onShow: () => void; label?: string };
}

export function DataTable<T extends Record<string, any>>({
  title,
  primaryActionLabel = 'Nuevo',
  onPrimaryAction,
  primaryActionBlocked: blockedByCaller,
  primaryPermission,
  allowWhenReadOnly = false,
  headerActions,
  selectionActions,
  tabs = [],
  activeTab,
  onTabChange,
  searchTerm = '',
  onSearchChange,
  filterChips = [],
  filterConfigs = [],
  filterValues = {},
  onFilterChange,
  extraFilterCount = 0,
  onClearFilters,
  dateFilters = [],
  initialDateValues,
  initialFiltersOpen = false,
  sortOptions = [],
  columns,
  data: allData,
  getItemKey,
  entityLabel = 'registros',
  metricCards,
  pageSize = PAGE_SIZE,
  exportColumns,
  exportTitle,
  exportScreen,
  exportPermission,
  exportFilters = [],
  exportNotice,
  boardView,
  view = 'table',
  onViewChange,
  server,
  fresh: freshProp,
}: DataTableProps<T>) {
  const fresh = freshProp ?? (server?.fresh && server.onShowFresh ? { count: server.fresh, onShow: server.onShowFresh } : undefined);
  const showBoard = Boolean(boardView) && view === 'board';
  const { can, user } = useAuth();
  const { readOnly, reason: readOnlyReason } = useReadOnly();
  const primaryActionBlocked = blockedByCaller || (primaryPermission && !can(primaryPermission) ? noPermission(`usar «${primaryActionLabel}»`) : undefined) || (readOnly && !allowWhenReadOnly ? readOnlyReason : undefined);
  const stateKey = `table-state:${exportScreen || title}`;
  const [saved] = useState<SavedTable>(() => readSaved(stateKey));
  const [selected, setSelected] = useState<Set<string | number>>(new Set());
  const [showFilters, setShowFilters] = useState(initialFiltersOpen);
  const [showSort, setShowSort] = useState(false);
  const [blockedOpen, setBlockedOpen] = useState(false);
  const [dateValues, setDateValues] = useState<Record<string, DateFilterValue | null>>(initialDateValues ?? saved.dates ?? {});
  const [sortId, setSortId] = useState(() => (sortOptions.some((option) => option.id === saved.sortId) ? String(saved.sortId) : ''));
  const [sortDir, setSortDir] = useState<'asc' | 'desc'>(saved.sortDir === 'desc' ? 'desc' : 'asc');
  const [thenId, setThenId] = useState(() => (sortOptions.some((option) => option.id === saved.thenId) ? String(saved.thenId) : ''));
  const [thenDir, setThenDir] = useState<'asc' | 'desc'>(saved.thenDir === 'desc' ? 'desc' : 'asc');
  const [searchText, setSearchText] = useState(searchTerm || (onSearchChange ? saved.search ?? '' : ''));
  const searchRef = useRef<HTMLInputElement>(null);
  const titleRef = useRef<HTMLDivElement>(null);
  const sentSearch = useRef(searchTerm);
  const searchHandler = useRef(onSearchChange);

  useEffect(() => {
    searchHandler.current = onSearchChange;
  }, [onSearchChange]);

  useEffect(() => {
    if (searchTerm !== sentSearch.current) {
      sentSearch.current = searchTerm;
      setSearchText(searchTerm);
    }
  }, [searchTerm]);

  useEffect(() => {
    const fromUrl = typeof window !== 'undefined' && window.location.search.length > 1;
    if (!initialDateValues && saved.dates) {
      dateFilters.forEach((config) => {
        if (saved.dates?.[config.id]) config.onRange?.(dateRangeOf(saved.dates[config.id]));
      });
    }
    if (fromUrl || !onFilterChange || !saved.filters) return;
    const empty = (v: unknown) => v === undefined || v === null || v === '';
    if (!filterConfigs.every((config) => empty(filterValues[config.id]))) return;
    filterConfigs.forEach((config) => {
      const value = saved.filters?.[config.id];
      if (!empty(value)) onFilterChange(config.id, value);
    });
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  useEffect(() => {
    if (searchText === sentSearch.current) return;
    const timer = window.setTimeout(() => {
      sentSearch.current = searchText;
      searchHandler.current?.(searchText);
    }, 300);
    return () => window.clearTimeout(timer);
  }, [searchText]);

  useEffect(() => {
    const onKey = (e: KeyboardEvent) => {
      const target = e.target as HTMLElement | null;
      if (e.key !== '/' || e.ctrlKey || e.metaKey || e.altKey) return;
      if (target && (target.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(target.tagName))) return;
      if (!searchRef.current) return;
      e.preventDefault();
      searchRef.current.focus();
    };
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  }, []);

  const activeSort = sortOptions.find((option) => option.id === sortId);
  const sortType = activeSort?.type ?? 'text';
  const thenSort = activeSort && thenId !== sortId ? sortOptions.find((option) => option.id === thenId) : undefined;
  const thenType = thenSort?.type ?? 'text';
  const hasFilters = filterConfigs.length > 0 || dateFilters.length > 0 || filterChips.length > 0;
  const activeFilterCount =
    filterConfigs.filter((config) => filterValues[config.id] !== undefined && filterValues[config.id] !== null && filterValues[config.id] !== '').length +
    dateFilters.filter((config) => dateValues[config.id]).length +
    extraFilterCount;

  const changeDate = (config: DateFilterConfig<T>, value: DateFilterValue | null) => {
    setDateValues((current) => ({ ...current, [config.id]: value }));
    config.onRange?.(dateRangeOf(value));
  };

  const clearFilters = () => {
    filterConfigs.forEach((config) => {
      if (filterValues[config.id]) onFilterChange?.(config.id, '');
    });
    dateFilters.forEach((config) => {
      if (dateValues[config.id]) changeDate(config, null);
    });
    onClearFilters?.();
  };

  const chooseTab = (tabId: string) => {
    dateFilters.forEach((config) => {
      if (config.clearOnTab && dateValues[config.id]) changeDate(config, null);
    });
    onTabChange?.(tabId);
  };

  const changeSort = (id: string) => {
    setSortId(id);
    if (!id || id === thenId) setThenId('');
    const option = sortOptions.find((item) => item.id === id);
    if (option) setSortDir(SORT_DIRECTIONS[option.type ?? 'text'].first);
  };

  const sortOf = (col: Column<T>) => col.sortId
    ? sortOptions.find((option) => option.id === col.sortId)
    : sortOptions.find((option) => plain(option.label) === plain(col.header));

  const changeThen = (id: string) => {
    setThenId(id);
    const option = sortOptions.find((item) => item.id === id);
    if (option) setThenDir(SORT_DIRECTIONS[option.type ?? 'text'].first);
  };

  const sortByColumn = (option: SortOption<T>) => {
    if (sortId !== option.id) { changeSort(option.id); return; }
    const first = SORT_DIRECTIONS[option.type ?? 'text'].first;
    if (sortDir === first) setSortDir(first === 'asc' ? 'desc' : 'asc');
    else changeSort('');
  };

  const isServer = Boolean(server);
  const data = useMemo(() => {
    if (isServer) return allData;
    let rows = allData;

    dateFilters.forEach((config) => {
      const range = dateRangeOf(dateValues[config.id]);
      if (range) rows = rows.filter((item) => inDateRange(range, config.value(item), config.end?.(item)));
    });

    if (!activeSort) return rows;

    const empty = (v: unknown) => v === null || v === undefined || v === '';
    const compare = (option: SortOption<T>, dir: 'asc' | 'desc', a: T, b: T) => {
      const type = option.type ?? 'text';
      const factor = dir === 'asc' ? 1 : -1;
      const va = option.value(a);
      const vb = option.value(b);

      if (empty(va) || empty(vb)) return empty(va) === empty(vb) ? 0 : empty(va) ? 1 : -1;

      if (type === 'number') return (Number(va) - Number(vb)) * factor;
      if (type === 'date') return (new Date(String(va)).getTime() - new Date(String(vb)).getTime()) * factor;
      return String(va).localeCompare(String(vb), 'es', { sensitivity: 'base', numeric: true }) * factor;
    };

    return [...rows].sort((a, b) => compare(activeSort, sortDir, a, b) || (thenSort ? compare(thenSort, thenDir, a, b) : 0));
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [allData, dateValues, sortId, sortDir, thenId, thenDir, isServer]);

  const [page, setPage] = useState(1);
  const rowsKey = `table-rows:${exportScreen || title}`;
  const [rows, setRows] = useState<number>(() => {
    if (typeof window === 'undefined') return pageSize;
    try {
      const saved = Number(localStorage.getItem(rowsKey));
      return ROW_OPTIONS.includes(saved) ? saved : pageSize;
    } catch {
      return pageSize;
    }
  });
  const chooseRows = (value: number) => {
    setRows(value);
    setPage(1);
    try { localStorage.setItem(rowsKey, String(value)); } catch {}
  };
  const totalRows = server ? server.total : data.length;
  const pages = Math.max(1, Math.ceil(totalRows / rows));
  const currentPage = server && server.total === 0 ? page : Math.min(page, pages);
  const pageRows = server ? data : data.slice((currentPage - 1) * rows, currentPage * rows);
  const onQuery = server?.onQuery;
  const datesKey = JSON.stringify(dateValues);

  useEffect(() => {
    if (!onQuery) return;
    onQuery({
      page: currentPage,
      perPage: rows,
      sort: activeSort ? activeSort.id : undefined,
      dir: activeSort ? sortDir : undefined,
      then: thenSort ? thenSort.id : undefined,
      thenDir: thenSort ? thenDir : undefined,
      dates: Object.fromEntries(dateFilters.map((config) => [config.id, dateRangeOf(dateValues[config.id])])),
    });
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [onQuery, currentPage, rows, sortId, sortDir, thenId, thenDir, datesKey]);

  const serverLoading = Boolean(server?.loading);
  const filterKey = JSON.stringify(filterValues);

  const selectedRows = data.filter((item) => selected.has(getItemKey(item)));
  const allSelected = data.length > 0 && selectedRows.length === data.length;
  const toggleRow = (key: string | number) => setSelected((current) => {
    const next = new Set(current);
    if (next.has(key)) next.delete(key); else next.add(key);
    return next;
  });
  const toggleAll = () => setSelected(allSelected ? new Set() : new Set(data.map((item) => getItemKey(item))));

  const describeFilters = (): string[] => {
    const out: string[] = [];
    const tab = tabs.length > 1 ? tabs.find((t) => t.id === activeTab) : null;
    if (tab) out.push(`Pestaña: ${tab.label}`);
    if (searchText.trim()) out.push(`Búsqueda: "${searchText.trim()}"`);
    filterConfigs.forEach((config) => {
      const value = filterValues[config.id];
      if (value === undefined || value === null || value === '') return;
      const option = config.options?.find((o) => String(o.value) === String(value));
      out.push(`${config.label}: ${option?.label ?? value}`);
    });
    dateFilters.forEach((config) => {
      if (dateValues[config.id]) out.push(`${config.label}: ${describeDateFilter(dateValues[config.id])}`);
    });
    out.push(...exportFilters);
    if (activeSort) out.push(`Orden: ${activeSort.label} (${SORT_DIRECTIONS[sortType][sortDir]})${thenSort ? `, luego ${thenSort.label} (${SORT_DIRECTIONS[thenType][thenDir]})` : ''}`);
    return out;
  };

  const pageSig = JSON.stringify([searchTerm, activeTab ?? '', filterKey, dateValues, sortId, sortDir, thenId, thenDir]);

  useEffect(() => {
    setPage(saved.page && saved.sig === pageSig ? saved.page : 1);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [pageSig]);

  useEffect(() => {
    try {
      sessionStorage.setItem(stateKey, JSON.stringify({ sortId, sortDir, thenId, thenDir, dates: dateValues, filters: filterValues, search: searchText, page, sig: pageSig }));
    } catch {}
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [stateKey, sortId, sortDir, thenId, thenDir, dateValues, filterKey, searchText, page, pageSig]);

  const noRows = pageRows.length === 0 && !serverLoading;
  const [emptyReady, setEmptyReady] = useState(false);
  useEffect(() => {
    if (!noRows) return;
    const timer = window.setTimeout(() => setEmptyReady(true), 600);
    return () => { window.clearTimeout(timer); setEmptyReady(false); };
  }, [noRows]);

  const hasSearch = Boolean(searchText.trim() || searchTerm.trim());
  const clearAll = () => {
    clearFilters();
    if (hasSearch) { setSearchText(''); sentSearch.current = ''; onSearchChange?.(''); }
  };

  return (
    <div className={styles.container}>
      <div className={styles.header}>
        <div className={styles.headerTop}>
          <div className={styles.titleGroup} ref={titleRef}>
            <h1 className={styles.title}>{title}</h1>
            <ScreenJump anchorRef={titleRef} />
          </div>

          <div className={styles.actionsGroup}>
            {headerActions}
            {onPrimaryAction && primaryActionBlocked && (
              <div className={`${styles.blockedAction} ${blockedOpen ? styles.blockedActionOpen : ''}`} data-primary-blocked>
                <button type="button" className={`${styles.btnPrimary} ${styles.btnPrimaryBlocked}`} aria-disabled="true" aria-describedby="primary-blocked-reason" aria-expanded={blockedOpen} onClick={(e) => { e.preventDefault(); setBlockedOpen((open) => !open); }} onBlur={() => setBlockedOpen(false)}>
                  <Lock size={16} className="text-brand-soft" aria-hidden="true" />
                  {primaryActionLabel}
                </button>
                <div id="primary-blocked-reason" role="tooltip" className={styles.blockedReason}>
                  {primaryActionBlocked}
                </div>
              </div>
            )}
            {onPrimaryAction && !primaryActionBlocked && (
              <button className={styles.btnPrimary} onClick={onPrimaryAction}>
                <Plus size={18} className="text-brand-soft stroke-[2.5]" />
                {primaryActionLabel}
              </button>
            )}
          </div>
        </div>

        {tabs.length > 0 && (
          <div className={styles.tabsContainer}>
            <div className={styles.tabsList}>
              {tabs.map((tab) => {
                const isActive = activeTab === tab.id;
                return (
                  <button
                    key={tab.id}
                    onClick={() => chooseTab(tab.id)}
                    className={styles.tabBtn}
                  >
                    {isActive && (
                      <motion.div
                        layoutId="activeTabBackground"
                        className={styles.activeIndicator}
                        transition={{ type: 'spring', stiffness: 400, damping: 30 }}
                      />
                    )}
                    <span className={isActive ? styles.tabTextActive : styles.tabText}>
                      {tab.label}
                    </span>
                    {tab.count !== undefined && (
                      <span className={`${styles.tabCount} ${isActive ? styles.tabCountActive : ''}`}>
                        {tab.count}
                      </span>
                    )}
                  </button>
                );
              })}
            </div>
          </div>
        )}
      </div>

      {metricCards && metricCards.length > 0 && (
        <div className="mt-4 mb-4 sm:mt-5 sm:mb-5 px-3 sm:px-4 relative z-10">
          <div className={`grid grid-cols-2 sm:grid-cols-3 gap-3 ${metricCards.length > 3 ? "xl:grid-cols-6 sm:gap-4" : "sm:gap-5"}`}>
            {metricCards.map((card, idx) => (
              <div
                key={idx}
                onClick={card.onClick}
                className={`relative overflow-hidden bg-white px-3 sm:px-4 py-3 rounded-2xl border border-slate-100 shadow-[0_4px_20px_-4px_rgba(0,0,0,0.05)] transition-all duration-300 ${
                  card.onClick ? 'cursor-pointer hover:-translate-y-1 hover:shadow-[0_10px_25px_-5px_rgba(0,0,0,0.08)] hover:border-slate-200' : ''
                } ${card.borderColorClass || ''}`}
              >
                <div className="flex items-center justify-between gap-2 sm:gap-0">
                  <div>
                    <span className="text-[10px] font-semibold tracking-wider text-slate-500 uppercase">
                      {card.title}
                    </span>
                    <div className="mt-0.5 text-lg sm:text-2xl font-extrabold tracking-tight text-slate-900">
                      {card.value}
                    </div>
                    {card.hint && <span className="block text-[11px] text-slate-500 leading-snug">{card.hint}</span>}
                  </div>
                  {card.icon && (
                    <div className={`hidden sm:block p-2 rounded-xl bg-slate-50 border border-slate-100 ${card.iconColorClass || 'text-slate-500'}`}>
                      {card.icon}
                    </div>
                  )}
                </div>
              </div>
            ))}
          </div>
        </div>
      )}

      <div className={styles.filterSection}>
        <div className={styles.filterTopRow}>
          <div className={styles.filterLeftGroup}>
            {onSearchChange && (
              <div className={styles.searchInputWrapper}>
                <Search size={16} className="text-brand-accent" />
                <input
                  ref={searchRef}
                  type="text"
                  placeholder="Buscar"
                  value={searchText}
                  onChange={(e) => setSearchText(e.target.value)}
                  className={styles.searchInput}
                  data-table-search
                />
              </div>
            )}

            {hasFilters && (
              <button
                type="button"
                data-toggle="filters"
                aria-label={activeFilterCount > 0 ? `Filtro (${activeFilterCount} activos)` : "Filtro"}
                aria-expanded={showFilters}
                onClick={() => setShowFilters(!showFilters)}
                className={`${styles.filterActionBtn} ${showFilters ? styles.filterActionBtnActive : ''}`}
              >
                <SlidersHorizontal size={15} className={showFilters ? 'text-[color:var(--brand-on)]' : 'text-brand-accent'} />
                <span className={styles.btnText}>Filtro</span>
                {activeFilterCount > 0
                  ? <span className={`${styles.countPill} ${showFilters ? styles.countPillOnDark : ''}`} data-filter-count>{activeFilterCount}</span>
                  : showFilters && <span className={styles.activeDot} />}
              </button>
            )}

            {sortOptions.length > 0 && (
              <button
                type="button"
                data-toggle="sort"
                aria-label={activeSort ? `Orden: ${activeSort.label}` : "Ordenar por"}
                aria-expanded={showSort}
                onClick={() => setShowSort(!showSort)}
                className={`${styles.filterActionBtn} ${showSort ? styles.filterActionBtnActive : ''}`}
              >
                <ArrowUpDown size={15} className={showSort ? 'text-[color:var(--brand-on)]' : 'text-brand-accent'} />
                <span className={`${styles.btnText} ${styles.btnTextCollapse}`}>
                  {activeSort ? `Orden: ${activeSort.label}` : 'Ordenar por'}
                </span>
                {showSort && !activeSort && <span className={styles.activeDot} />}
              </button>
            )}
          </div>

          <div className={styles.filterRightGroup}>
            {boardView && onViewChange && (
              <div className={styles.segmented} role="group" aria-label="Vista">
                {([['table', 'Tabla', Table2], ['board', 'Tablero', Columns3]] as const).map(([id, label, Icon]) => (
                  <button
                    key={id}
                    type="button"
                    data-view={id}
                    aria-pressed={view === id}
                    aria-label={label}
                    onClick={() => onViewChange(id)}
                    className={`${styles.segmentedBtn} ${view === id ? styles.segmentedBtnActive : ''} inline-flex items-center gap-1.5`}
                  >
                    <Icon size={14} />
                    <span className={styles.btnText}>{label}</span>
                  </button>
                ))}
              </div>
            )}
            {exportColumns && exportColumns.length > 0 && ((can('data.export') && (!exportPermission || can(exportPermission))) || (!user?.tenant && Boolean(user?.is_saas_admin))) && (
              <ExportMenu
                title={exportTitle ?? title}
                screen={exportScreen ?? (exportTitle ?? title)}
                columns={exportColumns}
                filtered={data}
                total={server ? server.total : undefined}
                fetchAll={server ? server.fetchAll : undefined}
                selected={selectedRows}
                filters={describeFilters()}
                notice={exportNotice}
              />
            )}
          </div>
        </div>

        <AnimatePresence>
          {showFilters && (
            <motion.div
              initial={{ height: 0, opacity: 0 }}
              animate={{ height: 'auto', opacity: 1 }}
              exit={{ height: 0, opacity: 0 }}
              transition={{ duration: 0.25, ease: 'easeInOut' }}
              className="overflow-hidden"
            >
              <div className={styles.filterDrawer}>
                <div className={styles.pillsList}>
                  <span className={styles.drawerLabel}>Filtrar por:</span>
                  
                  {filterConfigs.map((config) => {
                    const currentValue = filterValues[config.id];
                    
                    return (
                      <div key={config.id} className="relative inline-flex items-center">
                        <div className={styles.filterChip}>
                          <span className="text-xs leading-5 text-slate-500 mr-1">{config.label}:</span>
                          <Select
                            variant="chip"
                            ariaLabel={config.label}
                            placeholder="Todos"
                            value={currentValue || ''}
                            onChange={(e) => { if (onFilterChange) onFilterChange(config.id, String(e.target.value)); }}
                            options={config.options ?? []}
                          />
                        </div>
                      </div>
                    );
                  })}

                  {dateFilters.map((config) => (
                    <div key={config.id} className="relative inline-flex items-center">
                      <div className={styles.filterChip}>
                        <span className="text-xs leading-5 text-slate-500 mr-1">{config.label}:</span>
                        <DateFilter
                          label={config.label}
                          value={dateValues[config.id] ?? null}
                          onChange={(value) => changeDate(config, value)}
                          future={config.future}
                        />
                      </div>
                    </div>
                  ))}

                  {filterChips.map((chip, idx) => (
                    <button key={`chip-${idx}`} className={styles.filterChip}>
                      <span>{chip}</span>
                      <ChevronDown size={13} className="text-slate-500" />
                    </button>
                  ))}
                </div>

                <div className={styles.drawerActions}>
                  {activeFilterCount > 0 && (
                    <button type="button" data-clear-filters onClick={clearFilters} className={styles.advancedFiltersBtn}>
                      <X size={13} />
                      Limpiar filtros
                    </button>
                  )}
                  <button
                    onClick={() => setShowFilters(false)}
                    className={styles.closeDrawerBtn}
                    title="Cerrar barra de filtros"
                  >
                    <X size={14} />
                  </button>
                </div>
              </div>
            </motion.div>
          )}
        </AnimatePresence>

        <AnimatePresence>
          {showSort && sortOptions.length > 0 && (
            <motion.div
              initial={{ height: 0, opacity: 0 }}
              animate={{ height: 'auto', opacity: 1 }}
              exit={{ height: 0, opacity: 0 }}
              transition={{ duration: 0.25, ease: 'easeInOut' }}
              className="overflow-hidden"
            >
              <div className={styles.filterDrawer} data-sort-drawer>
                <div className={styles.pillsList}>
                  <span className={styles.drawerLabel}>Ordenar por:</span>

                  <div className="relative inline-flex items-center">
                    <div className={styles.filterChip}>
                      <span className="text-xs leading-5 text-slate-500 mr-1">Campo:</span>
                      <Select
                        variant="chip"
                        ariaLabel="Ordenar por"
                        placeholder="Sin ordenar"
                        value={sortId}
                        onChange={(e) => changeSort(String(e.target.value))}
                        options={sortOptions.map((option) => ({ value: option.id, label: option.label }))}
                      />
                    </div>
                  </div>

                  {activeSort && (
                    <div className={styles.segmented} role="group" aria-label="Sentido del orden">
                      {([SORT_DIRECTIONS[sortType].first, SORT_DIRECTIONS[sortType].first === 'asc' ? 'desc' : 'asc'] as const).map((dir) => (
                        <button
                          key={dir}
                          type="button"
                          data-sort-dir={dir}
                          aria-pressed={sortDir === dir}
                          onClick={() => setSortDir(dir)}
                          className={`${styles.segmentedBtn} ${sortDir === dir ? styles.segmentedBtnActive : ''}`}
                        >
                          {SORT_DIRECTIONS[sortType][dir]}
                        </button>
                      ))}
                    </div>
                  )}

                  {activeSort && sortOptions.length > 1 && (
                    <div className="relative inline-flex items-center" data-then-sort>
                      <div className={styles.filterChip}>
                        <span className="text-xs leading-5 text-slate-500 mr-1">Luego por:</span>
                        <Select
                          variant="chip"
                          ariaLabel="Luego ordenar por"
                          placeholder="Nada más"
                          value={thenSort ? thenId : ''}
                          onChange={(e) => changeThen(String(e.target.value))}
                          options={sortOptions.filter((option) => option.id !== sortId).map((option) => ({ value: option.id, label: option.label }))}
                        />
                      </div>
                    </div>
                  )}

                  {thenSort && (
                    <div className={styles.segmented} role="group" aria-label="Sentido del segundo orden">
                      {([SORT_DIRECTIONS[thenType].first, SORT_DIRECTIONS[thenType].first === 'asc' ? 'desc' : 'asc'] as const).map((dir) => (
                        <button
                          key={dir}
                          type="button"
                          data-then-dir={dir}
                          aria-pressed={thenDir === dir}
                          onClick={() => setThenDir(dir)}
                          className={`${styles.segmentedBtn} ${thenDir === dir ? styles.segmentedBtnActive : ''}`}
                        >
                          {SORT_DIRECTIONS[thenType][dir]}
                        </button>
                      ))}
                    </div>
                  )}
                </div>

                <div className={styles.drawerActions}>
                  {activeSort && (
                    <button type="button" data-clear-sort onClick={() => changeSort('')} className={styles.advancedFiltersBtn}>
                      <X size={13} />
                      Quitar orden
                    </button>
                  )}
                  <button onClick={() => setShowSort(false)} className={styles.closeDrawerBtn} title="Cerrar barra de orden">
                    <X size={14} />
                  </button>
                </div>
              </div>
            </motion.div>
          )}
        </AnimatePresence>
      </div>

      {fresh && fresh.count > 0 && (
        <div className="mx-3 sm:mx-4 mb-3 flex flex-wrap items-center justify-between gap-2 rounded-xl border border-sky-200 bg-sky-50 px-3 py-2 text-sm text-sky-900" role="status" data-fresh-rows>
          <span>{fresh.label ?? `${fresh.count === 1 ? `Hay 1 ${singularLabel(entityLabel)} más` : `Hay ${fresh.count} ${entityLabel} más`} desde la última vez. La lista no se movió para que no pierdas lo que estás viendo.`}</span>
          <button type="button" data-show-fresh onClick={fresh.onShow} className="font-semibold text-brand-accent hover:text-brand-ink">Mostrar</button>
        </div>
      )}

      {showBoard && boardView?.(data)}

      {!showBoard && (
      <div className={styles.tableContainer}>
        <table className={styles.table}>
          <thead className={styles.thead}>
            <tr>
              <th className={styles.thCheckbox}>
                <input type="checkbox" aria-label="Seleccionar todas las filas filtradas" data-select-all checked={allSelected} ref={(el) => { if (el) el.indeterminate = selectedRows.length > 0 && !allSelected; }} onChange={toggleAll} className="rounded border-slate-300 accent-brand cursor-pointer" />
              </th>
              {columns.map((col, idx) => {
                const option = sortOf(col);
                if (!option) return <th key={idx} className={styles.th}>{col.header}</th>;
                const isActive = sortId === option.id;
                return (
                  <th key={idx} className={styles.th} aria-sort={isActive ? (sortDir === 'asc' ? 'ascending' : 'descending') : undefined}>
                    <button
                      type="button"
                      data-sort-column={option.id}
                      title={isActive ? `Orden: ${SORT_DIRECTIONS[option.type ?? 'text'][sortDir]}. Toca para cambiar` : `Ordenar por ${option.label}`}
                      onClick={() => sortByColumn(option)}
                      className="inline-flex items-center gap-1 uppercase cursor-pointer hover:text-brand-ink"
                    >
                      {col.header}
                      {isActive
                        ? (sortDir === 'asc' ? <ArrowUp size={12} aria-hidden="true" /> : <ArrowDown size={12} aria-hidden="true" />)
                        : <ArrowUpDown size={11} aria-hidden="true" className="opacity-40" />}
                    </button>
                  </th>
                );
              })}
            </tr>
          </thead>
          <tbody>
            {noRows && emptyReady && (
              <tr data-table-empty>
                <td colSpan={columns.length + 1} className="px-4 py-10 text-center text-sm text-slate-500">
                  {activeFilterCount > 0 || hasSearch ? (
                    <span className="inline-flex flex-col items-center gap-2">
                      <span>No hay {entityLabel} que coincidan con la búsqueda o los filtros.</span>
                      <button type="button" data-empty-clear onClick={clearAll} className="font-semibold text-brand-accent hover:text-brand-ink">Quitar búsqueda y filtros</button>
                    </span>
                  ) : (
                    <span>No hay {entityLabel} para mostrar.</span>
                  )}
                </td>
              </tr>
            )}
            {pageRows.map((item) => (
              <tr key={getItemKey(item)} className={styles.tr}>
                <td className={styles.thCheckbox} onClick={(e) => e.stopPropagation()}>
                  <input type="checkbox" aria-label="Seleccionar fila" data-select-row checked={selected.has(getItemKey(item))} onChange={() => toggleRow(getItemKey(item))} className="rounded border-slate-300 accent-brand cursor-pointer" />
                </td>
                {columns.map((col, idx) => (
                  <td key={idx} className={col.className || styles.td}>
                    {col.cell
                      ? col.cell(item)
                      : col.accessorKey
                      ? String(item[col.accessorKey] ?? '')
                      : null}
                  </td>
                ))}
              </tr>
            ))}
          </tbody>
        </table>
      </div>
      )}

      <div className={styles.footer}>
        <span className="flex items-center gap-2">
          <span className={styles.counterBadge}>
            {totalRows} {totalRows === 1 ? singularLabel(entityLabel) : entityLabel}
          </span>
          {selectedRows.length > 0 && (
            <span className="text-xs text-slate-500" data-selected-count>
              {selectedRows.length} {selectedRows.length === 1 ? 'seleccionada' : 'seleccionadas'} ·{' '}
              <button type="button" onClick={() => setSelected(new Set())} className="font-semibold text-brand-accent hover:text-brand-ink">Quitar selección</button>
            </span>
          )}
          {selectedRows.length > 0 && selectionActions && (
            <span className="flex flex-wrap items-center gap-2" data-selection-actions>{selectionActions(selectedRows, () => setSelected(new Set()))}</span>
          )}
        </span>

        {!showBoard && (
        <div className={styles.paginationGroup}>
          <span className="flex items-center gap-1.5 text-xs text-slate-500" data-rows-per-page>
            Filas
            <Select
              variant="chip"
              ariaLabel="Filas por página"
              clearable={false}
              align="right"
              value={rows}
              onChange={(e) => chooseRows(Number(e.target.value))}
              options={ROW_OPTIONS.map((option) => ({ value: option, label: String(option) }))}
            />
          </span>
          <span className={styles.pageInfo} data-page-info>
            {totalRows > 0
              ? `${(currentPage - 1) * rows + 1}–${Math.min(currentPage * rows, totalRows)} · Página ${currentPage} de ${pages}`
              : `Página ${currentPage} de ${pages}`}
          </span>
          <div className={styles.paginationBtns}>
            <button type="button" data-page="prev" aria-label="Página anterior" className={styles.pageBtn} disabled={currentPage <= 1} onClick={() => setPage(currentPage - 1)}>
              <ChevronLeft size={16} />
            </button>
            <button type="button" data-page="next" aria-label="Página siguiente" className={styles.pageBtn} disabled={currentPage >= pages} onClick={() => setPage(currentPage + 1)}>
              <ChevronRight size={16} />
            </button>
          </div>
        </div>
        )}
      </div>
    </div>
  );
}