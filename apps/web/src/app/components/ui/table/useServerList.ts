'use client';

import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { api } from '@/lib/axios';
import type { DateRange } from './dateFilters';

export interface ServerQuery {
  page: number;
  perPage: number;
  sort?: string;
  dir?: 'asc' | 'desc';
  then?: string;
  thenDir?: 'asc' | 'desc';
  dates: Record<string, DateRange | null>;
}

export interface ServerPaging<T> {
  total: number;
  loading: boolean;
  onQuery: (query: ServerQuery) => void;
  fetchAll: (limit: number, onProgress?: (done: number) => void) => Promise<T[]>;
  fresh?: number;
  onShowFresh?: () => void;
  failed?: boolean;
  error?: string;
  retry?: () => void;
}

export interface ServerPage<R> {
  data: R[];
  total: number;
  current_page?: number;
  per_page?: number;
  last_page?: number;
}

const EXPORT_CHUNK = 500;
export const EXPORT_MAX = 20000;

const clean = (params: Record<string, unknown>) => Object.fromEntries(Object.entries(params).filter(([, value]) => value !== undefined && value !== null && value !== ''));

const queryParams = (query: ServerQuery) => ({
  page: query.page,
  per_page: query.perPage,
  ...(query.sort ? { sort: query.sort, dir: query.dir ?? 'desc' } : {}),
  ...(query.sort && query.then ? { then: query.then, then_dir: query.thenDir ?? 'asc' } : {}),
  ...Object.fromEntries(Object.entries(query.dates).flatMap(([id, range]) => (range ? [[`${id}_from`, range.from], [`${id}_to`, range.to]] : []))),
});

const sameIds = <T>(a: T[], b: T[], key: (row: T) => string | number) => a.length === b.length && a.every((row, i) => key(row) === key(b[i]));

export function useServerList<T, P extends ServerPage<unknown> = ServerPage<T>>({
  url,
  params,
  map,
  enabled = true,
  errorMessage,
  onError,
  onSuccess,
  rowKey,
}: {
  url: string;
  params: Record<string, unknown>;
  map?: (row: P['data'][number]) => T;
  enabled?: boolean;
  errorMessage?: (error: unknown) => string;
  onError?: (error: unknown) => void;
  onSuccess?: (response: P) => void;
  rowKey?: (row: T) => string | number;
}) {
  const [query, setQuery] = useState<ServerQuery | null>(null);
  const [response, setResponse] = useState<P | null>(null);
  const [rows, setRows] = useState<T[]>([]);
  const [loading, setLoading] = useState(true);
  const [fresh, setFresh] = useState(0);
  const [failed, setFailed] = useState(false);
  const [error, setError] = useState('');
  const pending = useRef<T[] | null>(null);
  const rowsRef = useRef<T[]>([]);
  const seq = useRef(0);
  const mapRef = useRef(map);
  const errorRef = useRef(onError);
  const messageRef = useRef(errorMessage);
  const successRef = useRef(onSuccess);

  useEffect(() => {
    mapRef.current = map;
    errorRef.current = onError;
    messageRef.current = errorMessage;
    successRef.current = onSuccess;
    rowsRef.current = rows;
  });
  const paramsKey = JSON.stringify(clean(params));
  const cleanParams = useMemo(() => JSON.parse(paramsKey) as Record<string, unknown>, [paramsKey]);

  const fetchPage = useCallback(async (q: ServerQuery) => {
    const res = await api.get<P>(url, { params: { ...cleanParams, ...queryParams(q) } });
    const list = (res.data?.data ?? []).map((row: P['data'][number]) => (mapRef.current ? mapRef.current(row) : (row as T)));
    return { data: res.data, list };
  }, [url, cleanParams]);

  const load = useCallback((mode: 'replace' | 'soft' = 'replace') => {
    if (!enabled || !query) return;
    const id = ++seq.current;
    if (mode === 'replace') setLoading(true);
    fetchPage(query)
      .then(({ data, list }) => {
        if (id !== seq.current) return;
        setFailed(false);
        setError('');
        setResponse(data);
        successRef.current?.(data);
        const current = rowsRef.current;
        const shown = new Set(current.map((row) => (rowKey ? rowKey(row) : '')));
        const added = mode === 'soft' && rowKey && !sameIds(current, list, rowKey) ? list.filter((row) => !shown.has(rowKey(row))).length : 0;
        if (added > 0 && rowKey) {
          const byKey = new Map(list.map((row) => [rowKey(row), row]));
          pending.current = list;
          setFresh(added);
          setRows(current.map((row) => byKey.get(rowKey(row)) ?? row));
        } else {
          pending.current = null;
          setFresh(0);
          setRows(list);
        }
      })
      .catch((error) => {
        if (id !== seq.current) return;
        if (mode === 'replace' || !rowsRef.current.length) {
          setFailed(true);
          setError(messageRef.current?.(error) ?? '');
        }
        errorRef.current?.(error);
      })
      .finally(() => {
        if (id === seq.current) setLoading(false);
      });
  }, [enabled, query, fetchPage, rowKey]);

  useEffect(() => {
    const timer = window.setTimeout(() => load('replace'), 40);
    return () => window.clearTimeout(timer);
  }, [load]);

  const onQuery = useCallback((next: ServerQuery) => {
    setQuery((current) => (current && JSON.stringify(current) === JSON.stringify(next) ? current : next));
  }, []);

  const fetchAll = useCallback(async (limit: number, onProgress?: (done: number) => void) => {
    if (!query) return [];
    const wanted = Math.min(limit, EXPORT_MAX);
    const out: T[] = [];
    let page = 1;
    while (out.length < wanted) {
      const { data, list } = await fetchPage({ ...query, page, perPage: EXPORT_CHUNK });
      out.push(...list);
      onProgress?.(Math.min(out.length, wanted));
      if (list.length < EXPORT_CHUNK || out.length >= Number(data?.total ?? 0)) break;
      page += 1;
    }
    return out.slice(0, wanted);
  }, [query, fetchPage]);

  const showFresh = useCallback(() => {
    if (pending.current) setRows(pending.current);
    pending.current = null;
    setFresh(0);
  }, []);

  const server: ServerPaging<T> = {
    total: Number(response?.total ?? 0),
    loading,
    onQuery,
    fetchAll,
    fresh,
    onShowFresh: showFresh,
    failed,
    error,
    retry: () => load('replace'),
  };

  return {
    rows,
    setRows,
    response,
    loading,
    server,
    reload: () => load('replace'),
    refresh: () => load(rowKey ? 'soft' : 'replace'),
  };
}
