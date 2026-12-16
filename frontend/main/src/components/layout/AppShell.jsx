import { useEffect, useLayoutEffect, useRef, useState } from 'react';
import { Link, matchPath, NavLink, Outlet, useLocation } from 'react-router-dom';
import { ChevronLeft, ChevronRight, LogOut, Menu, Settings } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { useAuth } from '../../context/AuthContext';
import { NotificationProvider } from '../../context/NotificationContext';
import { BellAnchor } from '../../../../feedback/BellFeedback';
import NotificationBellMenu from '../notification/NotificationBellMenu';
import Badge from '../ui/Badge';
import { PASSWORD_SETTINGS_PATH } from '../../features/auth/auth.utils';
import Logo from './Logo';
import styles from './AppShell.module.css';

const MOBILE_SIDEBAR = '(max-width: 960px)';
const SIDEBAR_PREFERENCE = 'syriatel:desktop-sidebar-hidden';

function readDesktopSidebarPreference() {
  try {
    return localStorage.getItem(SIDEBAR_PREFERENCE) === 'true';
  } catch {
    return false;
  }
}

/**
 * الهيكل المشترك لكل الأدوار: شريط جانبي + شريط علوي + محتوى الصفحة.
 * يُغذّى بـ module (انظر src/roles/index.js) فيعرض قائمة الدور المناسب.
 */
export default function AppShell({ module }) {
  const { token, user } = useAuth();
  if (user?.must_change_password === true) return <ShellContent module={module} passwordChangeRequired />;
  if (module.role === 'TRAINEE' && user?.survey_only === true) return <ShellContent module={module} surveyOnly />;
  return (
    <NotificationProvider key={token} accessToken={token} userId={user?.sub} role={module.role}>
      <ShellContent module={module} />
    </NotificationProvider>
  );
}

function ShellContent({ module, passwordChangeRequired = false, surveyOnly = false }) {
  const { t, i18n } = useTranslation();
  const ClosePanel = i18n.dir() === "rtl" ? ChevronRight : ChevronLeft;
  const { logout } = useAuth();
  const { pathname, search, hash, state } = useLocation();
  const params = new URLSearchParams(search);
  const pageView = JSON.stringify(["tab", "trainee", "program", "archiveProgram", "view", "group"]
    .map((key) => params.get(key)));
  const [isMobile, setIsMobile] = useState(() => window.matchMedia?.(MOBILE_SIDEBAR)?.matches ?? false);
  const [desktopHidden, setDesktopHidden] = useState(readDesktopSidebarPreference);
  const [menuOpen, setMenuOpen] = useState(false);
  const main = useRef(null);
  const openButton = useRef(null);
  const closeButton = useRef(null);
  const focusNext = useRef(null);
  const sidebarVisible = isMobile ? menuOpen : !desktopHidden;
  const navigation = surveyOnly ? module.nav.filter(({ path }) => path === 'surveys') : module.nav;
  const entryPath = passwordChangeRequired ? PASSWORD_SETTINGS_PATH : surveyOnly ? 'surveys' : 'dashboard';

  useEffect(() => {
    const media = window.matchMedia?.(MOBILE_SIDEBAR);
    if (!media) return;
    const update = () => {
      setIsMobile(media.matches);
      setMenuOpen(false);
    };
    media.addEventListener('change', update);
    return () => media.removeEventListener('change', update);
  }, []);

  useEffect(() => {
    if (!focusNext.current) return;
    (sidebarVisible ? closeButton : openButton).current?.focus();
    focusNext.current = null;
  }, [sidebarVisible]);

  function changeSidebar(visible) {
    focusNext.current = true;
    if (isMobile) {
      setMenuOpen(visible);
      return;
    }
    setDesktopHidden(!visible);
    try {
      localStorage.setItem(SIDEBAR_PREFERENCE, String(!visible));
    } catch {
      // The current view still works when storage is unavailable.
    }
  }

  const [bellOpen, setBellOpen] = useState(false);
  useEffect(() => {
    setMenuOpen(false);
    setBellOpen(false);
  }, [pathname]);

  useLayoutEffect(() => {
    main.current.scrollTop = 0;
  }, [pathname, pageView]);

  const current = [...module.nav, ...(module.accountNav ?? []), ...(module.extraRoutes ?? [])].find(
    ({ path, labelKey }) => labelKey && matchPath({ path: `${module.basePath}/${path}`, end: false }, pathname),
  );
  const roleName = t(`role.${module.role}`);

  return (
    <div className={styles.shell}>
      {menuOpen && <div className={styles.backdrop} onClick={() => changeSidebar(false)} />}

      <aside id="staff-sidebar" inert={!sidebarVisible ? '' : undefined}
        className={`${styles.sidebar} ${menuOpen ? styles.sidebarOpen : ''} ${desktopHidden ? styles.desktopHidden : ''}`}>
        <div className={styles.brand}>
          <div className={styles.brandRow}>
            <Link
              className={styles.logoLink}
              to={`${module.basePath}/${entryPath}`}
              aria-label={passwordChangeRequired || surveyOnly ? t('appTitle') : `${t('appTitle')} · ${t('hr:nav.dashboard')}`}
              onClick={() => setMenuOpen(false)}
            >
              <Logo height={50} />
            </Link>
            <button type="button" ref={closeButton} className={`headerControl ${styles.sidebarClose}`}
              aria-label={t('action.closeMenu')} onClick={() => changeSidebar(false)}>
              <ClosePanel size={20} aria-hidden="true" />
            </button>
          </div>
          <span className={styles.brandName}>{t('appTitle')}</span>
        </div>

        {!passwordChangeRequired && <nav className={styles.nav}>
          {navigation.map(({ path, icon: Icon, labelKey }) => (
            <NavLink
              key={path}
              to={`${module.basePath}/${path}`}
              className={({ isActive }) => `${styles.link} ${isActive ? styles.active : ''}`}
            >
              <Icon size={19} />
              <span>{t(labelKey)}</span>
            </NavLink>
          ))}
        </nav>}

        <button type="button" className={styles.logout} onClick={logout}>
          <LogOut size={19} />
          <span>{t('action.logout')}</span>
        </button>
      </aside>

      <div ref={main} className={styles.main} data-page-scroll-frame="">
        <header className={`${styles.topbar} ${bellOpen ? styles.topbarElevated : ''}`}>
          <div className={styles.titleGroup}>
            <button
              type="button"
              ref={openButton}
              className={`headerControl ${styles.menuBtn} ${desktopHidden ? styles.menuBtnDesktop : ''}`}
              onClick={() => {
                setBellOpen(false);
                changeSidebar(!sidebarVisible);
              }}
              aria-expanded={sidebarVisible}
              aria-controls="staff-sidebar"
              aria-label={t(sidebarVisible && isMobile ? 'action.closeMenu' : 'action.openMenu')}
            >
              <Menu size={20} aria-hidden="true" />
            </button>
            <div className={styles.noticeSpace}>
              {!passwordChangeRequired && !surveyOnly && <>
                <BellAnchor />
                <NotificationBellMenu
                  basePath={module.basePath}
                  role={module.role}
                  open={bellOpen}
                  onOpenChange={setBellOpen}
                />
              </>}
              <div className={styles.heading}>
                {current && <h2>{t(current.labelKey)}</h2>}
                {!module.accountNav?.includes(current) && (
                  <span className={current ? styles.roleWithHeading : undefined}>
                    <Badge tone="red">{roleName}</Badge>
                  </span>
                )}
              </div>
            </div>
          </div>

          {!passwordChangeRequired && !surveyOnly && <div className={styles.tools}>
            <NavLink
              to={`${module.basePath}/settings`}
              state={pathname === `${module.basePath}/settings` ? state : { settingsReturn: pathname + search + hash }}
              className="headerControl"
              aria-label={t('account:settings.title')}
              title={t('account:settings.title')}
            >
              <Settings size={21} aria-hidden="true" />
            </NavLink>
          </div>}
        </header>

        <main className={styles.content}>
          <Outlet />
        </main>
      </div>
    </div>
  );
}
