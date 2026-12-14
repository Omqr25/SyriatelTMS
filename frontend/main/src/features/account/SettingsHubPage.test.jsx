import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { afterEach, expect, it, vi } from 'vitest';
import { MemoryRouter, Outlet, Route, Routes } from 'react-router-dom';
import { ACCESS_TOKEN_KEY } from '../../Api/axios';
import { getUnreadCount, registerNotificationTokenApi, revokeNotificationTokenApi } from '../../Api/notificationApi';
import { NotificationProvider } from '../../context/NotificationContext';
import { deleteBrowserToken, hasBrowserPush, requestForToken } from '../../firebase/firebase';
import SettingsHubPage from './SettingsHubPage';
import SettingsPage from './SettingsPage';
import AccountProfile from './AccountProfile';

vi.mock('./useAccountProfile', () => ({ default: () => ({ loading: true }) }));
vi.mock('./ProfilePhotoEditor', () => ({ default: ({ children }) => children }));
vi.mock('./usePasswordSettings', () => ({
  default: () => ({ status: 'idle', minimum: 8, form: {}, visible: {}, errors: {} }),
}));

vi.mock('../../Api/notificationApi', () => ({
  getUnreadCount: vi.fn(),
  registerNotificationTokenApi: vi.fn(),
  revokeNotificationTokenApi: vi.fn(),
}));

vi.mock('../../firebase/firebase', () => ({
  hasBrowserPush: vi.fn(() => false),
  requestForToken: vi.fn(),
  deleteBrowserToken: vi.fn(async () => false),
  subscribeToForegroundPush: vi.fn(() => () => {}),
}));

vi.mock('react-i18next', () => ({
  useTranslation: () => ({
    t: (key) => key,
    i18n: { resolvedLanguage: 'en', changeLanguage: vi.fn() },
  }),
}));

const accessToken = `header.${btoa(JSON.stringify({ sub: 42 }))}.signature`;

afterEach(() => {
  cleanup();
  localStorage.clear();
  vi.unstubAllGlobals();
  vi.clearAllMocks();
  hasBrowserPush.mockReturnValue(false);
});

function showSettingsHub(entry = "/") {
  localStorage.setItem(ACCESS_TOKEN_KEY, accessToken);
  vi.stubGlobal('caches', {
    open: vi.fn(async () => ({ put: vi.fn(async () => {}) })),
    delete: vi.fn(async () => true),
  });
  getUnreadCount.mockResolvedValue(0);

  render(
    <MemoryRouter initialEntries={[entry]} future={{ v7_startTransition: true, v7_relativeSplatPath: true }}>
      <NotificationProvider accessToken={accessToken} userId={42}>
        <SettingsHubPage />
      </NotificationProvider>
    </MemoryRouter>,
  );
}

function getPushSwitch() {
  return screen.getByRole('switch', { name: 'hr:notificationsPage.pushTitle' });
}

it.each([
  [{ pathname: '/hr/settings', state: { settingsReturn: '/hr/trainees?tab=attendance#records' } }, '/hr/trainees?tab=attendance#records'],
  ['/supervisor/settings', '/supervisor/dashboard'],
  [{ pathname: '/trainee/settings', state: { settingsReturn: '/hr/dashboard' } }, '/trainee/dashboard'],
])('returns to the previous role page or the role dashboard', (entry, target) => {
  showSettingsHub(entry);
  expect(screen.getByRole('link', { name: 'action.back' }).getAttribute('href')).toBe(target);
});

it.each(['hr', 'supervisor', 'trainee'])('returns from both account screens to %s settings', (role) => {
  const base = `/${role}`;
  const previous = `${base}/dashboard?view=recent#summary`;
  render(
    <MemoryRouter initialEntries={[{ pathname: `${base}/settings`, state: { settingsReturn: previous } }]}>
      <Routes>
        <Route path={base} element={<Outlet />}>
          <Route path="settings" element={<SettingsHubPage />} />
          <Route path="profile" element={<AccountProfile role={role} />} />
          <Route path="settings/password" element={<SettingsPage />} />
        </Route>
      </Routes>
    </MemoryRouter>,
  );
  const back = () => screen.getByRole('link', { name: 'action.back' });
  for (const label of [/profile.title/, /settings.changePassword/]) {
    fireEvent.click(screen.getByRole('link', { name: label }));
    expect(back().getAttribute('href')).toBe(`${base}/settings`);
    fireEvent.click(back());
    expect(back().getAttribute('href')).toBe(previous);
  }
});

it('registers browsers that already granted permission when a session opens', async () => {
  hasBrowserPush.mockReturnValue(true);
  const requestPermission = vi.fn();
  vi.stubGlobal('Notification', { permission: 'granted', requestPermission });
  requestForToken.mockResolvedValue('existing-browser-token');
  registerNotificationTokenApi.mockResolvedValue({});

  showSettingsHub();

  await waitFor(() => expect(registerNotificationTokenApi).toHaveBeenCalledWith(
    'existing-browser-token',
    accessToken,
  ));
  expect(requestPermission).not.toHaveBeenCalled();

  const toggle = getPushSwitch();
  expect(toggle.getAttribute('aria-checked')).toBe('true');
  expect(toggle.disabled).toBe(false);
  expect(screen.getByText('hr:notificationsPage.pushEnabledHint')).toBeTruthy();
});

it('asks for browser permission on switch toggle and retries a failed registration', async () => {
  hasBrowserPush.mockReturnValue(true);
  const browser = {
    permission: 'default',
    requestPermission: vi.fn(async () => {
      browser.permission = 'granted';
      return 'granted';
    }),
  };
  vi.stubGlobal('Notification', browser);
  requestForToken.mockResolvedValue('new-browser-token');
  registerNotificationTokenApi.mockRejectedValueOnce(new Error('Offline')).mockResolvedValueOnce({});

  showSettingsHub();

  const toggle = await waitFor(() => {
    const button = getPushSwitch();
    expect(button.disabled).toBe(false);
    return button;
  });
  expect(toggle.getAttribute('aria-checked')).toBe('false');
  expect(screen.getByText('hr:notificationsPage.pushOffHint')).toBeTruthy();
  expect(browser.requestPermission).not.toHaveBeenCalled();

  fireEvent.click(toggle);
  const alert = await screen.findByRole('alert');
  expect(alert.textContent).toBe('hr:notificationsPage.browserPushError');
  expect(toggle.getAttribute('aria-checked')).toBe('false');
  expect(toggle.disabled).toBe(false);

  fireEvent.click(toggle);
  await waitFor(() => expect(toggle.getAttribute('aria-checked')).toBe('true'));
  expect(screen.queryByRole('alert')).toBeNull();
  expect(browser.requestPermission).toHaveBeenCalledTimes(1);
  expect(registerNotificationTokenApi).toHaveBeenCalledTimes(2);
});

it('revokes the token when browser notifications are disabled and supports retrying a failed disable', async () => {
  hasBrowserPush.mockReturnValue(true);
  vi.stubGlobal('Notification', { permission: 'granted' });
  requestForToken.mockResolvedValue('device-to-revoke');
  registerNotificationTokenApi.mockResolvedValue({});
  revokeNotificationTokenApi.mockRejectedValueOnce(new Error('Offline')).mockResolvedValueOnce({});
  deleteBrowserToken.mockResolvedValue(false);

  showSettingsHub();

  const toggle = await waitFor(() => {
    const button = getPushSwitch();
    expect(button.getAttribute('aria-checked')).toBe('true');
    return button;
  });

  fireEvent.click(toggle);
  const alert = await screen.findByRole('alert');
  expect(alert.textContent).toBe('hr:notificationsPage.disableBrowserPushError');
  expect(toggle.getAttribute('aria-checked')).toBe('true');
  expect(toggle.disabled).toBe(false);

  fireEvent.click(toggle);
  await waitFor(() => expect(toggle.getAttribute('aria-checked')).toBe('false'));
  expect(screen.queryByRole('alert')).toBeNull();
  expect(revokeNotificationTokenApi).toHaveBeenCalledWith('device-to-revoke', accessToken);
});

it('disables the switch and shows blocked guidance when browser notifications are denied', async () => {
  hasBrowserPush.mockReturnValue(true);
  vi.stubGlobal('Notification', { permission: 'denied' });

  showSettingsHub();

  await screen.findByText('hr:notificationsPage.browserPushBlocked');
  const toggle = getPushSwitch();
  expect(toggle.disabled).toBe(true);
  expect(toggle.getAttribute('aria-checked')).toBe('false');
});

it('disables the switch when browser notifications are unavailable or rendered outside NotificationProvider', () => {
  hasBrowserPush.mockReturnValue(false);
  showSettingsHub();

  let toggle = getPushSwitch();
  expect(toggle.disabled).toBe(true);
  expect(toggle.getAttribute('aria-checked')).toBe('false');
  expect(screen.getByText('hr:notificationsPage.browserPushUnavailable')).toBeTruthy();

  cleanup();
  render(
    <MemoryRouter future={{ v7_startTransition: true, v7_relativeSplatPath: true }}>
      <SettingsHubPage />
    </MemoryRouter>,
  );

  toggle = getPushSwitch();
  expect(toggle.disabled).toBe(true);
  expect(toggle.getAttribute('aria-checked')).toBe('false');
  expect(screen.getByText('hr:notificationsPage.browserPushUnavailable')).toBeTruthy();
});
