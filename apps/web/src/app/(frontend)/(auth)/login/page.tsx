'use client';

import { useEffect, useState } from 'react';
import Link from 'next/link';
import { useRouter } from 'next/navigation';
import { api } from '@/lib/axios';
import { enterPanel } from '@/features/web/measure';
import { endDemo } from '@/lib/session';
import { keepPackage, packageId } from '@/features/packages/chosen';
import { keepGift } from '@/features/gift-cards/chosen';
import { withProductLogo } from '@/lib/brand';
import { useAuth } from '@/hooks/useAuth';
import { usePlatform } from '@/hooks/usePlatform';
import { LOGIN_PATTERNS } from '@/features/platform/loginPatterns';
import Switch from '@/app/components/common/Switch';
import TurnstileBox from '@/app/components/common/TurnstileBox';
import RichTextView from '@/app/components/common/RichTextView';
import { motion, AnimatePresence } from 'framer-motion';
import { TenantSelectModal, LoginAccount } from '@/features/auth/components/TenantSelectModal';
import PasswordRules, { PASSWORD_HINT, PASSWORD_WEAK, strongPassword } from '@/features/auth/components/PasswordRules';
import { 
  Building2, 
  Lock, 
  Mail, 
  Eye, 
  EyeOff, 
  ArrowRight, 
  UserPlus,
  User,
  LogIn,
  KeyRound
} from 'lucide-react';
import type { AccesosSchemas } from '@/types/panel';

export default function AuthPage() {
  const router = useRouter();
  const { login: authContextLogin } = useAuth();
  const { platform } = usePlatform();
  const look = platform.look.login;
  const brand = withProductLogo(platform.look.brand, platform.product_name);
  const photo = look.background === 'image' ? look.image_url ?? look.photo_url ?? null : null;
  const panelBackground = photo
    ? { backgroundImage: `url("${photo}")`, backgroundSize: 'cover', backgroundPosition: 'center' }
    : LOGIN_PATTERNS[look.background];
  
  const [authMode, setAuthMode] = useState<'login' | 'register'>('login');
  const [showPassword, setShowPassword] = useState(false);
  const [isLoading, setIsLoading] = useState(false);
  const [errorMessage, setErrorMessage] = useState<string | null>(null);
  const [idleNotice, setIdleNotice] = useState<string | null>(null);

  const [loginEmail, setLoginEmail] = useState('');

  useEffect(() => {
    const reason = localStorage.getItem('logout_reason');
    if (reason?.startsWith('idle:')) {
      const minutes = Number(reason.split(':')[1]);
      const span = minutes % 60 === 0 ? `${minutes / 60} ${minutes === 60 ? 'hora' : 'horas'}` : `${minutes} ${minutes === 1 ? 'minuto' : 'minutos'}`;
      setIdleNotice(`Tu sesión se cerró porque ${minutes === 60 ? 'pasó' : 'pasaron'} ${span} sin actividad. Vuelve a ingresar para continuar.`);
    } else if (reason === 'expired') {
      setIdleNotice('Tu sesión venció por seguridad. Vuelve a ingresar para continuar.');
    }
    localStorage.removeItem('logout_reason');
  }, []);

  useEffect(() => {
    const switchEmail = sessionStorage.getItem('switch_account_email');
    if (switchEmail) {
      setLoginEmail(switchEmail);
      sessionStorage.removeItem('switch_account_email');
    }
  }, []);
  const [loginPassword, setLoginPassword] = useState('');
  const [captchaKey, setCaptchaKey] = useState<string | null>(null);
  const [captchaToken, setCaptchaToken] = useState('');
  const [captchaReset, setCaptchaReset] = useState(0);

  const [regFirstName, setRegFirstName] = useState('');
  const [regLastName, setRegLastName] = useState('');
  const [regEmail, setRegEmail] = useState('');
  const [regPassword, setRegPassword] = useState('');
  const [regTenantCode, setRegTenantCode] = useState('');
  const [regCompany, setRegCompany] = useState<{ code: string; name: string; privacy: string } | null>(null);
  const [regPrivacy, setRegPrivacy] = useState(false);
  const [regPrivacyOpen, setRegPrivacyOpen] = useState(false);

  useEffect(() => {
    if (regTenantCode.length !== 8) return;
    let active = true;
    api.get(`/signup-info/${regTenantCode}`)
      .then((res) => { if (active) setRegCompany({ code: regTenantCode, name: res.data.name, privacy: res.data.privacy?.html ?? '' }); })
      .catch(() => { if (active) setRegCompany(null); });
    return () => { active = false; };
  }, [regTenantCode]);

  const [regSlug, setRegSlug] = useState<string | null>(null);
  const [regSite, setRegSite] = useState<{ name: string; privacy: string } | null>(null);
  const [regSiteError, setRegSiteError] = useState<string | null>(null);

  const [buying, setBuying] = useState<'package' | 'gift' | null>(null);
  const [openSession, setOpenSession] = useState<{ name: string | null; company: string } | null>(null);

  useEffect(() => {
    endDemo();
    const params = new URLSearchParams(window.location.search);
    const id = packageId(params.get('paquete'));
    const gift = params.get('regalar') === '1';
    if (!id && !gift) return;
    if (id) keepPackage(id);
    else keepGift();
    setBuying(id ? 'package' : 'gift');
    if (!localStorage.getItem('auth_token')) return;
    let active = true;
    api.get<AccesosSchemas['AuthUser']>('/user')
      .then((res) => { if (active && res.data.account_type === 'customer') setOpenSession({ name: res.data.first_name, company: res.data.tenant?.name ?? '' }); })
      .catch(() => undefined);
    return () => { active = false; };
  }, []);

  useEffect(() => {
    const slug = new URLSearchParams(window.location.search).get('registro');
    if (!slug) return;
    let active = true;
    setRegSlug(slug);
    setAuthMode('register');
    api.get(`/signup-info/site/${encodeURIComponent(slug)}`)
      .then((res) => { if (active) setRegSite({ name: res.data.name, privacy: res.data.privacy?.html ?? '' }); })
      .catch((err) => { if (active) setRegSiteError(err.response?.data?.message || 'No encontramos esa empresa.'); });
    return () => { active = false; };
  }, []);

  const useCode = () => {
    setRegSlug(null);
    setRegSite(null);
    setRegSiteError(null);
    setRegPrivacy(false);
    setRegPrivacyOpen(false);
  };

  const regInfo = regSlug ? regSite : regCompany && regCompany.code === regTenantCode ? regCompany : null;

  const [accounts, setAccounts] = useState<LoginAccount[]>([]);
  const [loadingAccountId, setLoadingAccountId] = useState<string | null>(null);
  const [selectError, setSelectError] = useState<string | null>(null);
  const [challenge, setChallenge] = useState<{ id: string; email_hint: string; minutes: number; trust_days: number } | null>(null);
  const [code, setCode] = useState('');
  const [trust, setTrust] = useState(true);
  const [codeNotice, setCodeNotice] = useState('');

  const deviceKey = (email: string) => `trusted_device:${email.trim().toLowerCase()}`;
  const readDevice = (email: string) => {
    try {
      return localStorage.getItem(deviceKey(email));
    } catch {
      return null;
    }
  };

  const deviceId = () => {
    try {
      let id = localStorage.getItem('device_id');
      if (!id || !/^[A-Za-z0-9_-]{16,64}$/.test(id)) {
        const bytes = new Uint8Array(24);
        crypto.getRandomValues(bytes);
        id = Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('');
        localStorage.setItem('device_id', id);
      }
      return id;
    } catch {
      return null;
    }
  };

  const afterLogin = async (data: AccesosSchemas['LoginResult']) => {
    if (data.requires_code) {
      setAccounts([]);
      setCode('');
      setCodeNotice('');
      setChallenge({ id: data.challenge ?? '', email_hint: data.email_hint ?? '', minutes: data.minutes ?? 0, trust_days: data.trust_days ?? 0 });
      return;
    }

    await completeSession(data);
  };

  const handleVerifyCode = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!challenge) return;
    setIsLoading(true);
    setErrorMessage(null);

    try {
      const response = await api.post<AccesosSchemas['LoginResult']>('/login/verify', { challenge: challenge.id, code, trust, device_id: deviceId() });
      if (response.data.device_token) {
        try {
          localStorage.setItem(deviceKey(loginEmail), response.data.device_token);
        } catch {
        }
      }
      await completeSession(response.data);
    } catch (err: any) {
      const errors = err.response?.data?.errors;
      setErrorMessage((errors ? (Object.values(errors)[0] as string[])?.[0] : null) || err.response?.data?.message || 'No se pudo comprobar el código.');
      setCode('');
    } finally {
      setIsLoading(false);
    }
  };

  const handleResendCode = async () => {
    if (!challenge) return;
    setErrorMessage(null);
    setCodeNotice('');

    try {
      const response = await api.post<AccesosSchemas['Message']>('/login/resend', { challenge: challenge.id });
      setCodeNotice(response.data.message);
    } catch (err: any) {
      const errors = err.response?.data?.errors;
      setErrorMessage((errors ? (Object.values(errors)[0] as string[])?.[0] : null) || err.response?.data?.message || 'No se pudo enviar otro código.');
    }
  };

  const completeSession = async (data: AccesosSchemas['LoginResult']) => {
    const token = data.access_token;
    const userData = data.user;

    if (!token) {
      throw new Error('Respuesta inválida del servidor');
    }

    localStorage.setItem('last_activity', String(Date.now()));
    localStorage.setItem('auth_token', token);
    api.defaults.headers.common['Authorization'] = `Bearer ${token}`;
    if (userData) {
      localStorage.setItem('user', JSON.stringify(userData));
    }

    if (userData && typeof authContextLogin === 'function') {
      try {
        await authContextLogin(token, userData);
      } catch {
      }
    }

    enterPanel(userData?.account_type === 'customer' ? '/portal' : '/home', (path) => router.push(path));
  };

  const handleLoginSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    setIsLoading(true);
    setErrorMessage(null);

    try {
      const response = await api.post<AccesosSchemas['LoginResult']>('/login', {
        email: loginEmail,
        password: loginPassword,
        device_token: readDevice(loginEmail),
        device_id: deviceId(),
        ...(captchaKey ? { turnstile_token: captchaToken } : {}),
      });

      setCaptchaKey(null);
      setCaptchaToken('');

      if (response.data.requires_tenant_selection) {
        setSelectError(null);
        setAccounts(response.data.accounts ?? []);
        return;
      }

      await afterLogin(response.data);
    } catch (err: any) {
      const nextCaptcha = err.response?.data?.captcha_site_key;
      if (nextCaptcha) {
        setCaptchaKey(nextCaptcha);
        setCaptchaToken('');
        setCaptchaReset((value) => value + 1);
      }
      setErrorMessage(
        err.response?.data?.message || err.message || 'Credenciales incorrectas o error al conectar con el servidor'
      );
    } finally {
      setIsLoading(false);
    }
  };

  const handleSelectAccount = async (account: LoginAccount) => {
    setLoadingAccountId(account.account_id);
    setSelectError(null);

    try {
      const response = await api.post<AccesosSchemas['LoginResult']>('/login', {
        email: loginEmail,
        password: loginPassword,
        account_id: account.account_id,
        device_token: readDevice(loginEmail),
        device_id: deviceId(),
      });

      setLoadingAccountId(null);
      await afterLogin(response.data);
    } catch (err: any) {
      setSelectError(
        err.response?.data?.message || err.message || 'No se pudo ingresar a la empresa seleccionada'
      );
      setLoadingAccountId(null);
    }
  };

  const handleRegisterSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!strongPassword(regPassword)) {
      setErrorMessage(PASSWORD_WEAK);
      return;
    }
    if (regInfo && !regPrivacy) {
      setErrorMessage(`Para crear tu cuenta, acepta la política de privacidad de ${regInfo.name}.`);
      return;
    }
    setIsLoading(true);
    setErrorMessage(null);

    try {
      const response = await api.post<AccesosSchemas['LoginResult']>('/register-customer', {
        ...(regSlug ? { tenant_slug: regSlug } : { tenant_code: regTenantCode }),
        first_name: regFirstName,
        last_name: regLastName,
        email: regEmail,
        password: regPassword,
        accept_privacy: regPrivacy,
      });

      if (response.data.invite_sent) {
        setLoginEmail(regEmail);
        setAuthMode('login');
        setIdleNotice(response.data.message ?? 'Te enviamos un enlace a tu correo para crear tu contraseña.');
        return;
      }
      if (response.data.requires_code) {
        setLoginEmail(regEmail);
        setAuthMode('login');
      }
      await afterLogin(response.data);
    } catch (err: any) {
      const errors = err.response?.data?.errors;
      const firstError = errors ? (Object.values(errors)[0] as string[])?.[0] : null;
      setErrorMessage(
        firstError || err.response?.data?.message || err.message || 'Error al completar el registro. Inténtalo nuevamente.'
      );
    } finally {
      setIsLoading(false);
    }
  };

  const keepGoing = buying && openSession && <Link href="/portal" className="inline-block text-sm font-bold text-brand-accent underline underline-offset-4" data-continue-session>Seguir como {openSession.name} en {openSession.company}</Link>;

  const switchMode = (mode: 'login' | 'register') => {
    setErrorMessage(null);
    setAuthMode(mode);
  };

  return (
    <div className="min-h-screen w-full bg-white font-sans text-ink">
      <div className="min-h-screen grid grid-cols-1 lg:grid-cols-2">

        <div
          className={`hidden lg:flex min-h-screen bg-brand text-white flex-col justify-end relative overflow-hidden ${look.panel_side === 'right' ? 'lg:order-last' : ''}`}
          style={panelBackground}
          data-login-panel={look.background}
        >
          <div className={`relative space-y-5 p-10 xl:p-14 ${photo ? 'bg-brand' : ''}`}>
            {(brand.logo_dark_url ?? brand.logo_url) ? (
              <img src={(brand.logo_dark_url ?? brand.logo_url)!} alt={platform.product_name} className="h-10 max-w-48 object-contain" data-login-logo />
            ) : <span className="block text-xl font-semibold" data-product-name>{platform.product_name}</span>}
            {authMode === 'login' ? (
              <div className="space-y-2">
                {look.tag && <p className="font-semibold">{look.tag}</p>}
                <h2 className="text-3xl xl:text-4xl font-semibold tracking-tight leading-tight text-balance" data-login-title>{look.title}{look.highlight && <> {look.highlight}</>}</h2>
                {look.description && <p className="max-w-[48ch] text-lg">{look.description}</p>}
              </div>
            ) : (
              <div className="space-y-2">
                <h2 className="text-3xl xl:text-4xl font-semibold tracking-tight leading-tight text-balance">Crea tu cuenta con el código de tu empresa.</h2>
                <p className="max-w-[48ch] text-lg">La empresa que te atiende te entrega un código de 8 dígitos para registrarte.</p>
              </div>
            )}
            {authMode === 'login' && look.cards.length > 0 && <ul className="space-y-1.5" data-login-cards>{look.cards.map((card, index) => <li key={index}><b className="font-semibold">{card.title}</b>{card.text && <>. {card.text}</>}</li>)}</ul>}
            <p className="text-sm">© {new Date().getFullYear()} {platform.product_name}{brand.made_by && <> · {brand.made_by_url ? <a href={brand.made_by_url} target="_blank" rel="noreferrer" className="underline underline-offset-2">{brand.made_by}</a> : brand.made_by}</>}</p>
          </div>
        </div>

        <div className="w-full max-w-xl mx-auto px-5 py-8 sm:p-12 flex flex-col justify-center bg-white relative">
          
          <AnimatePresence mode="wait">
            {authMode === 'login' ? (
              <motion.div
                key="login-form"
                initial={{ opacity: 0, x: 20 }}
                animate={{ opacity: 1, x: 0 }}
                exit={{ opacity: 0, x: -20 }}
                transition={{ duration: 0.25 }}
                className="flex flex-col space-y-6"
              >
                <div className="space-y-2">
                  <div className="flex items-center justify-between">
                    <div className="flex items-center gap-2 lg:hidden">
                      {brand.logo_url ? (
                        <img src={brand.logo_url} alt={platform.product_name} className="h-8 max-w-40 object-contain" />
                      ) : (
                        <>
                          <div className="min-w-8 h-8 px-1 rounded-xl bg-brand text-brand-soft flex items-center justify-center font-bold text-[13px]">
                            {brand.short_name ?? <Building2 className="w-4 h-4" />}
                          </div>
                          <span className="font-semibold text-brand-ink text-lg">{platform.product_name}</span>
                        </>
                      )}
                    </div>
                  </div>

                  <h1 className="text-3xl sm:text-4xl font-semibold text-brand-ink tracking-tight pt-2">
                    {challenge ? 'Revisa tu correo' : 'Iniciar sesión'}
                  </h1>
                  <p className="text-base text-slate-500 font-medium">
                    {challenge ? 'Escribe el código para terminar de entrar.' : 'Ingresa con tu correo y contraseña.'}
                  </p>
                </div>

                {buying && !challenge && <p role="status" className="text-sm font-semibold text-brand-ink" data-buying-package>{buying === 'gift' ? 'Inicia sesión y te llevamos a regalar tu gift card.' : 'Inicia sesión y te llevamos al paquete que elegiste.'}</p>}{!challenge && keepGoing}

                {idleNotice && !errorMessage && !challenge && (
                  <div data-notice="idle" className="p-3 rounded-xl bg-brand-soft/15 border border-brand-soft/50 text-brand-ink text-sm font-medium">
                    {idleNotice}
                  </div>
                )}

                {errorMessage && (
                  <div role="alert" className="p-3 rounded-xl bg-red-50 border border-red-200 text-red-600 text-sm font-medium">
                    {errorMessage}
                  </div>
                )}

                {challenge ? (
                  <form onSubmit={handleVerifyCode} className="space-y-4" data-code-step>
                    <div className="p-3 rounded-xl bg-brand-soft/15 border border-brand-soft/50 text-brand-ink text-sm font-medium">
                      Te enviamos un código de 6 dígitos a <span className="font-bold">{challenge.email_hint}</span>. Vence en {challenge.minutes} {challenge.minutes === 1 ? 'minuto' : 'minutos'}.
                    </div>
                    <div className="space-y-1.5">
                      <label htmlFor="login-code" className="block text-[15px] font-semibold text-brand-ink">
                        Código de ingreso
                      </label>
                      <input
                        id="login-code"
                        type="text"
                        inputMode="numeric"
                        autoComplete="one-time-code"
                        autoFocus
                        required
                        pattern="[0-9]{6}"
                        maxLength={6}
                        value={code}
                        onChange={(e) => setCode(e.target.value.replace(/[^0-9]/g, ''))}
                        placeholder="000000"
                        className="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl text-xl tracking-[0.5em] text-center font-mono font-bold text-slate-800 placeholder-slate-300 focus:outline-hidden focus:border-brand-accent focus:bg-white focus:ring-2 focus:ring-brand-accent/20 transition-all"
                      />
                    </div>
                    <div className="flex items-center justify-between gap-3 rounded-xl border border-slate-200 bg-slate-50 px-3.5 py-2.5">
                      <span className="text-sm text-slate-700 font-medium">Confiar en este equipo {challenge.trust_days} {challenge.trust_days === 1 ? 'día' : 'días'} (no volver a pedir el código aquí)</span>
                      <Switch checked={trust} onChange={setTrust} label="Confiar en este equipo" />
                    </div>
                    {codeNotice && <p data-code-notice className="text-sm text-emerald-700 font-medium">{codeNotice}</p>}
                    <button
                      type="submit"
                      disabled={isLoading || code.length !== 6}
                      className="w-full bg-brand hover:bg-brand-hover text-white font-bold py-3 px-6 rounded-lg flex items-center justify-center gap-2 text-base transition-colors disabled:opacity-70 cursor-pointer"
                    >
                      {isLoading ? <div className="w-5 h-5 border-2 border-white border-t-transparent rounded-full animate-spin" /> : <><span>Entrar</span><ArrowRight className="w-4 h-4 text-brand-soft" /></>}
                    </button>
                    <div className="flex items-center justify-between text-sm font-semibold">
                      <button type="button" data-code-back onClick={() => { setChallenge(null); setCode(''); setErrorMessage(null); setCodeNotice(''); }} className="text-slate-500 hover:text-brand-ink cursor-pointer">Volver</button>
                      <button type="button" data-code-resend disabled={isLoading} onClick={handleResendCode} className="text-brand-accent hover:text-brand-ink cursor-pointer disabled:opacity-50">¿No te llegó? Enviar otro código</button>
                    </div>
                  </form>
                ) : (
                <form onSubmit={handleLoginSubmit} className="space-y-4">
                  <div className="space-y-1.5">
                    <label className="block text-[15px] font-semibold text-brand-ink">
                      Correo electrónico
                    </label>
                    <div className="relative">
                      <div className="absolute inset-y-0 left-0 pl-3.5 flex items-center pointer-events-none text-slate-500">
                        <Mail className="w-4 h-4" />
                      </div>
                      <input
                        type="email"
                        required
                        value={loginEmail}
                        onChange={(e) => setLoginEmail(e.target.value)}
                        placeholder="usuario@empresa.com"
                        className="w-full pl-10 pr-4 py-2.5 min-h-12 bg-white border border-slate-500 rounded-lg text-base text-ink font-medium placeholder-slate-400 focus:outline-hidden focus:border-brand-accent focus:bg-white focus:ring-2 focus:ring-brand-accent/20 transition-all"
                      />
                    </div>
                  </div>

                  <div className="space-y-1.5">
                    <div className="flex items-center justify-between">
                      <label className="block text-[15px] font-semibold text-brand-ink">
                        Contraseña
                      </label>
                      <Link
                        href="/recuperar"
                        className="text-sm font-semibold text-brand-accent hover:text-brand-ink transition-colors"
                      >
                        ¿Olvidaste tu contraseña?
                      </Link>
                    </div>
                    
                    <div className="relative">
                      <div className="absolute inset-y-0 left-0 pl-3.5 flex items-center pointer-events-none text-slate-500">
                        <Lock className="w-4 h-4" />
                      </div>
                      <input
                        type={showPassword ? 'text' : 'password'}
                        required
                        value={loginPassword}
                        onChange={(e) => setLoginPassword(e.target.value)}
                        placeholder="••••••••"
                        className="w-full pl-10 pr-10 py-2.5 min-h-12 bg-white border border-slate-500 rounded-lg text-base text-ink font-medium placeholder-slate-400 focus:outline-hidden focus:border-brand-accent focus:bg-white focus:ring-2 focus:ring-brand-accent/20 transition-all"
                      />
                      <button
                        type="button"
                        onClick={() => setShowPassword(!showPassword)}
                        aria-label={showPassword ? 'Ocultar la contraseña' : 'Mostrar la contraseña'}
                        aria-pressed={showPassword}
                        className="absolute inset-y-0 right-0 pr-3.5 flex items-center text-slate-500 hover:text-slate-700 transition-colors"
                      >
                        {showPassword ? <EyeOff className="w-4 h-4" /> : <Eye className="w-4 h-4" />}
                      </button>
                    </div>
                  </div>

                  <TurnstileBox siteKey={captchaKey} onToken={setCaptchaToken} resetKey={captchaReset} />

                  <button
                    type="submit"
                    disabled={isLoading}
                    className="w-full bg-brand hover:bg-brand-hover text-white font-bold py-3 px-6 rounded-lg flex items-center justify-center gap-2 text-base transition-colors disabled:opacity-70 cursor-pointer"
                  >
                    {isLoading ? (
                      <div className="w-5 h-5 border-2 border-white border-t-transparent rounded-full animate-spin" />
                    ) : (
                      <>
                        <span>Ingresar al sistema</span>
                        <ArrowRight className="w-4 h-4 text-brand-soft" />
                      </>
                    )}
                  </button>
                </form>
                )}

                <div className="border-t border-slate-100 pt-4 space-y-2">
                  <div className="flex items-center justify-between text-sm text-slate-500 font-medium">
                    <span>¿Tienes un código de empresa?</span>
                    <button
                      type="button"
                      onClick={() => switchMode('register')}
                      className="inline-flex items-center gap-1 text-brand-accent hover:text-brand-ink font-bold transition-colors cursor-pointer"
                    >
                      <KeyRound className="w-3.5 h-3.5" />
                      Crear cuenta de cliente
                    </button>
                  </div>
                  <div className="flex items-center justify-between text-sm text-slate-500 font-medium">
                    <span>¿No tienes una cuenta de empresa?</span>
                    <button 
                      type="button"
                      onClick={() => router.push('/register')}
                      className="inline-flex items-center gap-1 text-brand-accent hover:text-brand-ink font-bold transition-colors cursor-pointer"
                    >
                      <UserPlus className="w-3.5 h-3.5" />
                      Registrar mi empresa
                    </button>
                  </div>
                  <div className="flex items-center justify-between text-sm text-slate-500 font-medium">
                    <span>¿Algo no salió bien?</span>
                    <Link href="/reclamaciones" data-login-complaints className="text-brand-accent hover:text-brand-ink font-bold transition-colors">
                      Libro de Reclamaciones
                    </Link>
                  </div>
                </div>
              </motion.div>
            ) : (
              <motion.div
                key="register-form"
                initial={{ opacity: 0, x: -20 }}
                animate={{ opacity: 1, x: 0 }}
                exit={{ opacity: 0, x: 20 }}
                transition={{ duration: 0.25 }}
                className="flex flex-col space-y-4"
              >
                <div className="space-y-1">
                  <div className="flex items-center justify-between">
                    <span className="text-sm font-semibold text-brand-accent ">
                      Registro de Cliente
                    </span>
                  </div>

                  <h1 className="text-2xl font-black text-brand-ink tracking-tight">
                    Crea tu cuenta
                  </h1>
                  <p className="text-sm text-slate-500 font-medium">
                    {regSlug ? 'Ingresa tus datos para entrar a su portal.' : 'Ingresa tus datos y el código que te entregó la empresa.'}
                  </p>
                  {buying && <p role="status" className="text-sm font-semibold text-brand-ink" data-buying-package>{buying === 'gift' ? 'Después de crear tu cuenta te llevamos a regalar tu gift card. Si ya tienes una, inicia sesión.' : 'Después de crear tu cuenta te llevamos al paquete que elegiste. Si ya tienes una, inicia sesión.'}</p>}{keepGoing}
                </div>

                {errorMessage && (
                  <div role="alert" className="p-3 rounded-xl bg-red-50 border border-red-200 text-red-600 text-sm font-medium">
                    {errorMessage}
                  </div>
                )}

                <form onSubmit={handleRegisterSubmit} className="space-y-3">
                  {regSlug ? (
                  <div className="flex items-center justify-between gap-3 px-3.5 py-2.5 bg-slate-50 border border-slate-200 rounded-xl" data-signup-site={regSlug}>
                    <div className="flex items-center gap-2.5 min-w-0">
                      <Building2 className="w-4 h-4 shrink-0 text-slate-500" />
                      <p className="text-sm text-slate-600 font-medium truncate">
                        {regSite ? <>Te registras en <span className="font-bold text-brand-ink">{regSite.name}</span></> : regSiteError ?? 'Buscando la empresa…'}
                      </p>
                    </div>
                    <button type="button" onClick={useCode} className="shrink-0 text-[13px] font-bold text-brand-accent hover:underline">
                      Tengo un código
                    </button>
                  </div>
                  ) : (
                  <div className="space-y-1">
                    <label htmlFor="reg-tenant-code" className="block text-[15px] font-semibold text-brand-ink">
                      Código de Empresa
                    </label>
                    <div className="relative">
                      <div className="absolute inset-y-0 left-0 pl-3.5 flex items-center pointer-events-none text-slate-500">
                        <Building2 className="w-4 h-4" />
                      </div>
                      <input
                        id="reg-tenant-code"
                        type="text"
                        inputMode="numeric"
                        autoComplete="off"
                        required
                        pattern="[0-9]{8}"
                        maxLength={8}
                        value={regTenantCode}
                        onChange={(e) => { setRegTenantCode(e.target.value.replace(/[^0-9]/g, '')); setRegPrivacy(false); setRegPrivacyOpen(false); }}
                        placeholder="8 dígitos"
                        className="w-full pl-10 pr-4 py-2 min-h-12 bg-white border border-slate-500 rounded-lg text-base text-ink font-medium focus:outline-hidden focus:border-brand-accent focus:bg-white focus:ring-2 focus:ring-brand-accent/20 transition-all"
                      />
                    </div>
                    {regInfo && <p className="text-[13px] text-slate-500 font-medium" data-signup-company>Te registras en <span className="font-bold text-brand-ink">{regInfo.name}</span></p>}
                  </div>
                  )}

                  <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div className="space-y-1">
                      <label htmlFor="reg-first-name" className="block text-[15px] font-semibold text-brand-ink">
                        Nombres
                      </label>
                      <div className="relative">
                        <div className="absolute inset-y-0 left-0 pl-3.5 flex items-center pointer-events-none text-slate-500">
                          <User className="w-4 h-4" />
                        </div>
                        <input
                          id="reg-first-name"
                          type="text"
                          required
                          value={regFirstName}
                          onChange={(e) => setRegFirstName(e.target.value)}
                          placeholder="Juan"
                          className="w-full pl-10 pr-4 py-2 min-h-12 bg-white border border-slate-500 rounded-lg text-base text-ink font-medium focus:outline-hidden focus:border-brand-accent focus:bg-white focus:ring-2 focus:ring-brand-accent/20 transition-all"
                        />
                      </div>
                    </div>

                    <div className="space-y-1">
                      <label htmlFor="reg-last-name" className="block text-[15px] font-semibold text-brand-ink">
                        Apellidos
                      </label>
                      <div className="relative">
                        <div className="absolute inset-y-0 left-0 pl-3.5 flex items-center pointer-events-none text-slate-500">
                          <User className="w-4 h-4" />
                        </div>
                        <input
                          id="reg-last-name"
                          type="text"
                          required
                          value={regLastName}
                          onChange={(e) => setRegLastName(e.target.value)}
                          placeholder="Pérez"
                          className="w-full pl-10 pr-4 py-2 min-h-12 bg-white border border-slate-500 rounded-lg text-base text-ink font-medium focus:outline-hidden focus:border-brand-accent focus:bg-white focus:ring-2 focus:ring-brand-accent/20 transition-all"
                        />
                      </div>
                    </div>
                  </div>

                  <div className="space-y-1">
                    <label className="block text-[15px] font-semibold text-brand-ink">
                      Correo Electrónico
                    </label>
                    <div className="relative">
                      <div className="absolute inset-y-0 left-0 pl-3.5 flex items-center pointer-events-none text-slate-500">
                        <Mail className="w-4 h-4" />
                      </div>
                      <input
                        type="email"
                        required
                        value={regEmail}
                        onChange={(e) => setRegEmail(e.target.value)}
                        placeholder="tucorreo@gmail.com"
                        className="w-full pl-10 pr-4 py-2 min-h-12 bg-white border border-slate-500 rounded-lg text-base text-ink font-medium focus:outline-hidden focus:border-brand-accent focus:bg-white focus:ring-2 focus:ring-brand-accent/20 transition-all"
                      />
                    </div>
                  </div>

                  <div className="space-y-1">
                    <label className="block text-[15px] font-semibold text-brand-ink">
                      Contraseña
                    </label>
                    <div className="relative">
                      <div className="absolute inset-y-0 left-0 pl-3.5 flex items-center pointer-events-none text-slate-500">
                        <Lock className="w-4 h-4" />
                      </div>
                      <input
                        type={showPassword ? 'text' : 'password'}
                        required
                        minLength={8}
                        value={regPassword}
                        onChange={(e) => setRegPassword(e.target.value)}
                        placeholder="••••••••"
                        className="w-full pl-10 pr-10 py-2 min-h-12 bg-white border border-slate-500 rounded-lg text-base text-ink font-medium focus:outline-hidden focus:border-brand-accent focus:bg-white focus:ring-2 focus:ring-brand-accent/20 transition-all"
                      />
                      <button
                        type="button"
                        onClick={() => setShowPassword(!showPassword)}
                        aria-label={showPassword ? 'Ocultar la contraseña' : 'Mostrar la contraseña'}
                        aria-pressed={showPassword}
                        className="absolute inset-y-0 right-0 pr-3.5 flex items-center text-slate-500 hover:text-slate-700 transition-colors"
                      >
                        {showPassword ? <EyeOff className="w-4 h-4" /> : <Eye className="w-4 h-4" />}
                      </button>
                    </div>
                    {regPassword ? <PasswordRules value={regPassword} /> : <p className="text-[13px] text-slate-500" data-password-hint>{PASSWORD_HINT}</p>}
                  </div>

                  {regInfo && (
                    <div className="rounded-xl border border-slate-200 bg-slate-50 px-3.5 py-2.5 space-y-2" data-signup-privacy>
                      <div className="flex items-center justify-between gap-3">
                        <span className="text-sm text-slate-700 font-medium">
                          Acepto la política de privacidad de {regInfo.name}.{' '}
                          <button type="button" data-action="read-signup-privacy" onClick={() => setRegPrivacyOpen((open) => !open)} className="font-bold text-brand-accent hover:text-brand-ink">
                            {regPrivacyOpen ? 'Ocultarla' : 'Leerla'}
                          </button>
                        </span>
                        <Switch checked={regPrivacy} onChange={setRegPrivacy} label={`Acepto la política de privacidad de ${regInfo.name}`} />
                      </div>
                      {regPrivacyOpen && (
                        <div className="max-h-56 overflow-y-auto rounded-lg bg-white border border-slate-200 p-3 text-sm text-slate-700">
                          <RichTextView body={regInfo.privacy} className="[&_h2]:text-brand-ink [&_h3]:text-brand-ink" />
                        </div>
                      )}
                    </div>
                  )}

                  <button
                    type="submit"
                    disabled={isLoading}
                    className="w-full bg-brand hover:bg-brand-hover text-white font-bold py-3 px-6 rounded-lg flex items-center justify-center gap-2 text-base transition-colors disabled:opacity-70 cursor-pointer mt-2"
                  >
                    {isLoading ? (
                      <div className="w-5 h-5 border-2 border-white border-t-transparent rounded-full animate-spin" />
                    ) : (
                      <>
                        <span>Crear mi cuenta e Ingresar</span>
                        <ArrowRight className="w-4 h-4 text-brand-soft" />
                      </>
                    )}
                  </button>
                </form>

                <div className="border-t border-slate-100 pt-3">
                  <div className="flex items-center justify-between text-sm text-slate-500 font-medium">
                    <span>¿Ya tienes una cuenta?</span>
                    <button 
                      type="button"
                      onClick={() => switchMode('login')}
                      className="inline-flex items-center gap-1 text-brand-accent hover:text-brand-ink font-bold transition-colors cursor-pointer"
                    >
                      <LogIn className="w-3.5 h-3.5" />
                      Iniciar sesión
                    </button>
                  </div>
                </div>
              </motion.div>
            )}
          </AnimatePresence>

        </div>
      </div>

      <TenantSelectModal
        isOpen={accounts.length > 0}
        accounts={accounts}
        loadingAccountId={loadingAccountId}
        errorMessage={selectError}
        onSelect={handleSelectAccount}
        onClose={() => setAccounts([])}
      />
    </div>
  );
}