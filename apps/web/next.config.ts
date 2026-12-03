import type { NextConfig } from "next";
import { withPayload } from "@payloadcms/next/withPayload";

const isDev = process.env.NODE_ENV === "development";

const origin = (value: string | undefined) => {
  try {
    return value ? new URL(value).origin : "";
  } catch {
    return "";
  }
};

const api = origin(process.env.NEXT_PUBLIC_API_URL) || "http://localhost:8000";
const secure = !isDev && api.startsWith("https://");
const extra = (process.env.CSP_EXTRA_ORIGINS ?? "").split(",").map((item) => item.trim()).filter((item) => /^https:\/\/[^\s;,'"]+$/.test(item)).join(" ");

const analytics = "https://www.googletagmanager.com https://*.google-analytics.com https://*.analytics.google.com https://connect.facebook.net https://www.facebook.com";
const captcha = "https://challenges.cloudflare.com";

const csp = [
  "default-src 'self'",
  `script-src 'self' 'unsafe-inline'${isDev ? " 'unsafe-eval'" : ""} ${analytics} ${captcha} ${extra}`,
  "style-src 'self' 'unsafe-inline'",
  `img-src 'self' data: blob: https: ${api}`,
  "font-src 'self' data:",
  `connect-src 'self' ${api} https:${isDev ? " ws: http://localhost:*" : ""}`,
  `frame-src 'self' ${api} https:`,
  `media-src 'self' blob: data: ${api} https:`,
  "worker-src 'self' blob:",
  "object-src 'none'",
  "base-uri 'self'",
  `form-action 'self' ${api} https:`,
  "frame-ancestors 'self'",
  ...(secure ? ["upgrade-insecure-requests"] : []),
].map((item) => item.replace(/\s+/g, " ").trim()).join("; ");

const securityHeaders = [
  { key: "Content-Security-Policy", value: csp },
  { key: "X-Content-Type-Options", value: "nosniff" },
  { key: "Referrer-Policy", value: "strict-origin-when-cross-origin" },
  { key: "X-Frame-Options", value: "SAMEORIGIN" },
  { key: "Permissions-Policy", value: "camera=(), microphone=(), geolocation=()" },
  ...(secure ? [{ key: "Strict-Transport-Security", value: "max-age=31536000; includeSubDomains" }] : []),
];

const nextConfig: NextConfig = {
  poweredByHeader: false,
  experimental: { globalNotFound: true },
  async headers() {
    return [{ source: "/:path*", headers: securityHeaders }];
  },
};

export default withPayload(nextConfig, { devBundleServerPackages: false });
