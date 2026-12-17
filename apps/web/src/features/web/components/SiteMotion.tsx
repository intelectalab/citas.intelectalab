'use client';

import { useEffect } from 'react';

function countUp(el: HTMLElement) {
  const target = Number(el.dataset.count);
  if (!Number.isFinite(target) || el.dataset.counted) return;
  el.dataset.counted = '1';
  const reduce = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  if (reduce || target <= 0) {
    el.textContent = String(target);
    return;
  }
  const start = performance.now();
  const duration = 1200;
  const tick = (now: number) => {
    const t = Math.min(1, (now - start) / duration);
    el.textContent = String(Math.round(target * (1 - Math.pow(1 - t, 3))));
    if (t < 1) requestAnimationFrame(tick);
  };
  requestAnimationFrame(tick);
}

export default function SiteMotion() {
  useEffect(() => {
    const root = document.documentElement;
    const items = Array.from(document.querySelectorAll<HTMLElement>('[data-reveal]'));
    const show = (el: HTMLElement) => {
      el.setAttribute('data-shown', '');
      el.querySelectorAll<HTMLElement>('[data-count]').forEach(countUp);
    };

    if (!('IntersectionObserver' in window)) {
      items.forEach(show);
      root.classList.add('motion-ready');
      return;
    }

    const observer = new IntersectionObserver((entries) => {
      entries.forEach((entry) => {
        if (entry.isIntersecting) {
          show(entry.target as HTMLElement);
          observer.unobserve(entry.target);
        }
      });
      root.classList.add('motion-ready');
    }, { rootMargin: '0px 0px -8% 0px', threshold: 0.12 });

    const watched = new WeakSet<HTMLElement>();
    const watch = (el: HTMLElement) => {
      if (watched.has(el) || el.hasAttribute('data-shown')) return;
      watched.add(el);
      observer.observe(el);
    };
    items.forEach(watch);

    const late = new MutationObserver((changes) => {
      changes.forEach((change) => change.addedNodes.forEach((node) => {
        if (!(node instanceof HTMLElement)) return;
        if (node.hasAttribute('data-reveal')) watch(node);
        node.querySelectorAll<HTMLElement>('[data-reveal]').forEach(watch);
      }));
    });
    late.observe(document.body, { childList: true, subtree: true });

    return () => {
      late.disconnect();
      observer.disconnect();
      root.classList.remove('motion-ready');
    };
  }, []);

  return null;
}
