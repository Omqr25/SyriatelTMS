import { useEffect, useLayoutEffect, useRef, useState } from 'react';
import { Link, matchPath, NavLink, Outlet, useLocation } from 'react-router-dom';
import { MobileTabs } from "./PrimaryTabs";
import { ChevronDown, ChevronLeft, ChevronRight, LogOut, Menu, Settings } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { useAuth } from '../../context/AuthContext';
import { NotificationProvider } from '../../context/NotificationContext';
import NotificationBellMenu from '../notification/NotificationBellMenu';
import Badge from '../ui/Badge';
import { PASSWORD_SETTINGS_PATH } from '../../features/auth/auth.utils';
import Logo from './Logo';
import HeaderProfilePhoto from './HeaderProfilePhoto';
import { BellAnchor } from '../../feedback/BellFeedback';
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
  const { logout, user } = useAuth();
  const { pathname, search, hash, state } = useLocation();
  const params = new URLSearchParams(search);
  const pageView = JSON.stringify(["tab", "trainee", "program", "archiveProgram", "view", "group"]
    .map((key) => params.get(key)));
  const [isMobile, setIsMobile] = useState(() => window.matchMedia?.(MOBILE_SIDEBAR)?.matches ?? false);
  const [desktopHidden, setDesktopHidden] = useState(readDesktopSidebarPreference);
  const [menuOpen, setMenuOpen] = useState(false);
  const [tabTarget, setTabTarget] = useState(null);
  const main = useRef(null);
  const drawer = useRef(null);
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
      if (drawer.current?.contains(document.activeElement) || document.activeElement === openButton.current) {
        focusNext.current = true;
      }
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
  }, [sidebarVisible, isMobile]);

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

  function dismissLink(event) {
    if (menuOpen && !event.defaultPrevented && event.button === 0 &&
        !event.ctrlKey && !event.metaKey && !event.altKey && !event.shiftKey) changeSidebar(false);
  }

  function trapDrawer(event) {
    if (event.key === 'Escape') {
      event.stopPropagation();
      event.preventDefault();
      changeSidebar(false);
    }
    if (event.key !== 'Tab') return;
    const controls = [...drawer.current.querySelectorAll('a[href], button:enabled')]
      .filter(node => !node.closest('[hidden]'));
    const first = controls[0];
    const last = controls.at(-1);
    if (document.activeElement === (event.shiftKey ? first : last)) {
      event.preventDefault();
      (event.shiftKey ? last : first).focus();
    }
  }

  const [bellOpen, setBellOpen] = useState(false);
  useEffect(() => {
    if (menuOpen) changeSidebar(false);
  }, [pathname, search, hash]);

  useEffect(() => {
    setBellOpen(false);
  }, [pathname]);

  useLayoutEffect(() => {
    main.current.scrollTop = 0;
  }, [pathname, pageView]);

  const current = [...module.nav, ...(module.accountNav ?? []), ...(module.extraRoutes ?? [])].find(
    ({ path, labelKey }) => labelKey && matchPath({ path: `${module.basePath}/${path}`, end: false }, pathname),
  );
  const nestedTab = isMobile && module.extraRoutes?.find(route =>
    route.parentTab && matchPath(`${module.basePath}/${route.path}`, pathname),
  )?.parentTab;
  const roleName = t(`role.${module.role}`);

  return (
    <div className={styles.shell} onKeyDownCapture={menuOpen ? trapDrawer : undefined}>
      {menuOpen && <div className={styles.backdrop} onClick={() => changeSidebar(false)} />}

      <aside id="staff-sidebar" ref={drawer} role={menuOpen ? 'dialog' : undefined}
        aria-modal={menuOpen || undefined} aria-label={menuOpen ? roleName : undefined}
        inert={!sidebarVisible ? '' : undefined}
        className={`${styles.sidebar} ${menuOpen ? styles.sidebarOpen : ''} ${desktopHidden ? styles.desktopHidden : ''}`}>
        <div className={styles.brand}>
          <div className={styles.brandRow}>
            <Link
              className={styles.logoLink}
              to={`${module.basePath}/${entryPath}`}
              aria-label={passwordChangeRequired || surveyOnly ? t('appTitle') : `${t('appTitle')} · ${t('hr:nav.dashboard')}`}
              onClick={dismissLink}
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
          {navigation.map(({ path, icon: Icon, labelKey, tabs }) => isMobile && tabs ? (
            <SidebarGroup key={path} path={path} icon={Icon} label={t(labelKey)}
              active={current?.path === path} nestedTab={current?.path === path && nestedTab}
              open={menuOpen} setTarget={setTabTarget}>
              {selected => tabs.map(({ id, label, Count }) => {
                const url = `${module.basePath}/${path}`;
                const to = module.tabTarget?.(url, id, user, search) ?? { pathname: url, search: `?tab=${id}` };
                return <Link key={id} to={to} onClick={dismissLink}
                  aria-current={selected === id ? 'page' : undefined}
                  className={`${styles.link} ${selected === id ? styles.active : ''}`}>
                  {t(label, { ns: module.role.toLowerCase() })}
                  {Count && <Count />}
                </Link>;
              })}
            </SidebarGroup>
          ) : (
            <NavLink
              key={path} onClick={dismissLink}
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

      <div ref={main} inert={menuOpen ? '' : undefined} className={styles.main} data-page-scroll-frame="">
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
            {current && <h2>{t(current.labelKey)}</h2>}
            {!module.accountNav?.includes(current) && (
              <span className={current ? styles.roleWithHeading : undefined}>
                <Badge tone="red">{roleName}</Badge>
              </span>
            )}
          </div>

          {!passwordChangeRequired && !surveyOnly && <div className={styles.tools}>
            <NotificationBellMenu
              basePath={module.basePath}
              role={module.role}
              open={bellOpen}
              onOpenChange={setBellOpen}
            />
            <NavLink
              to={`${module.basePath}/settings`}
              state={pathname === `${module.basePath}/settings` ? state : { settingsReturn: pathname + search + hash }}
              className="headerControl"
              aria-label={t('account:settings.title')}
              title={t('account:settings.title')}
            >
              <Settings size={21} aria-hidden="true" />
            </NavLink>
            {module.role === 'TRAINEE' && <HeaderProfilePhoto />}
          </div>}
          {!passwordChangeRequired && !surveyOnly && <BellAnchor />}
        </header>

        <main className={styles.content}>
          <MobileTabs.Provider value={isMobile ? { target: tabTarget, close: () => changeSidebar(false) } : null}>
            <Outlet />
          </MobileTabs.Provider>
        </main>
      </div>
    </div>
  );
}

function SidebarGroup({ path, icon: Icon, label, active, nestedTab, open, setTarget, children }) {
  const [expanded, setExpanded] = useState(active);
  useLayoutEffect(() => {
    if (active && open) setExpanded(true);
  }, [active, open]);

  const hasPageTabs = active && !nestedTab;
  const id = `sidebar-${path}`;
  return (
    <div className={styles.group}>
      <button type="button" className={styles.link} aria-expanded={expanded} aria-controls={id}
        onClick={() => setExpanded(!expanded)}>
        <Icon size={19} aria-hidden="true" />
        <span>{label}</span>
        <ChevronDown size={16} aria-hidden="true" />
      </button>
      <div id={id} hidden={!expanded} ref={hasPageTabs ? setTarget : null}>
        {!hasPageTabs && expanded && open && children(nestedTab)}
      </div>
    </div>
  );
}
