'use client';

export default function CookieSettingsLink() {
  return (
    <button type="button" data-cookie-settings onClick={() => window.dispatchEvent(new Event('cookie-settings'))} className="text-[13px] font-semibold text-white hover:underline cursor-pointer">
      (elegir)
    </button>
  );
}
