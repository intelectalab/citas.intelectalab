'use client';

import { useCallback, useEffect, useRef, useState } from 'react';

export function useLoad<T>(fetch: () => Promise<T>, deps: unknown[], message: (error: any) => string) {
  const [data, setData] = useState<T | null>(null);
  const [error, setError] = useState('');
  const [loading, setLoading] = useState(true);
  const fetchRef = useRef(fetch);
  const messageRef = useRef(message);
  const seq = useRef(0);

  useEffect(() => {
    fetchRef.current = fetch;
    messageRef.current = message;
  });

  const reload = useCallback(() => {
    const id = ++seq.current;
    return fetchRef.current()
      .then((value) => {
        if (id !== seq.current) return;
        setData(value);
        setError('');
      })
      .catch((err) => {
        if (id === seq.current) setError(messageRef.current(err));
      })
      .finally(() => {
        if (id === seq.current) setLoading(false);
      });
  }, []);

  const key = JSON.stringify(deps);

  useEffect(() => {
    reload();
  }, [key, reload]);

  return { data, setData, error, setError, loading, setLoading, reload };
}
