import { useEffect, useState } from 'react';
import { Link, matchPath, NavLink, Outlet, useLocation } from 'react-router-dom';
import { BellRing, LogOut, Menu, Settings } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { useAuth } from '../../context/AuthContext';
import { NotificationProvider, useNotifications } from '../../context/NotificationContext';
import Badge from '../ui/Badge';
import { PASSWORD_SETTINGS_PATH } from '../../features/auth/auth.utils';
import Logo from './Logo';
import styles from './AppShell.module.css';

/**
 * الهيكل المشترك لكل الأدوار: شريط جانبي + شريط علوي + محتوى الصفحة.
 * يُغذّى بـ module (انظر src/roles/index.js) فيعرض قائمة الدور المناسب.
 */
export default function AppShell({ module }) {
  const { token, user } = useAuth();
  if (user?.must_change_password === true) return <ShellContent module={module} passwordChangeRequired />;
  return (
    <NotificationProvider key={token} accessToken={token} userId={user?.sub} role={module.role}>
      <ShellContent module={module} />
    </NotificationProvider>
  );
}

function ShellContent({ module, passwordChangeRequired = false }) {
  const { t } = useTranslation();
  const { logout } = useAuth();
  const { unreadCount, countUnavailable } = useNotifications() ?? {};
  const { pathname } = useLocation();
  const [menuOpen, setMenuOpen] = useState(false);
  useEffect(() => setMenuOpen(false), [pathname]);

  const current = [...module.nav, ...(module.accountNav ?? []), ...(module.extraRoutes ?? [])].find(
    ({ path, labelKey }) => labelKey && matchPath({ path: `${module.basePath}/${path}`, end: false }, pathname),
  );
  const roleName = t(`role.${module.role}`);

  return (
    <div className={styles.shell}>
      {menuOpen && <div className={styles.backdrop} onClick={() => setMenuOpen(false)} />}

      <aside id="staff-sidebar" className={`${styles.sidebar} ${menuOpen ? styles.sidebarOpen : ''}`}>
        <div className={styles.brand}>
          <Link
            className={styles.logoLink}
            to={`${module.basePath}/${passwordChangeRequired ? PASSWORD_SETTINGS_PATH : 'dashboard'}`}
            aria-label={passwordChangeRequired ? t('appTitle') : `${t('appTitle')} · ${t('hr:nav.dashboard')}`}
            onClick={() => setMenuOpen(false)}
          >
            <Logo height={50} />
          </Link>
          <span className={styles.brandName}>{t('appTitle')}</span>
        </div>

        {!passwordChangeRequired && <nav className={styles.nav}>
          {module.nav.map(({ path, icon: Icon, labelKey }) => (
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

      <div className={styles.main}>
        <header className={styles.topbar}>
          <div className={styles.titleGroup}>
            <button
              type="button"
              className={`headerControl ${styles.menuBtn}`}
              onClick={() => setMenuOpen((open) => !open)}
              aria-expanded={menuOpen}
              aria-controls="staff-sidebar"
              aria-label={t('action.openMenu')}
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

          {!passwordChangeRequired && <div className={styles.tools}>
            <NavLink
              to={`${module.basePath}/notification`}
              className="headerControl"
              aria-label={countUnavailable
                ? t('hr:notificationsPage.bellUnavailable')
                : unreadCount === null ? t('hr:notificationsPage.title')
                  : t('hr:notificationsPage.bellLabel', { count: unreadCount })}
            >
              <BellRing className="headerBell" size={19} aria-hidden="true" />
              {(unreadCount > 0 || countUnavailable) && (
                <span className={styles.unreadBadge} aria-hidden="true">
                  {unreadCount > 99 ? '99+' : unreadCount || '!'}
                </span>
              )}
            </NavLink>
            <NavLink
              to={`${module.basePath}/settings`}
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
