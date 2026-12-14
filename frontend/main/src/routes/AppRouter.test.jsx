import { act, cleanup, fireEvent, render, screen } from '@testing-library/react';
import { MemoryRouter, useLocation } from 'react-router-dom';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import api, { ACCESS_TOKEN_KEY } from '../Api/axios';
import { AuthProvider } from '../context/AuthContext';
import i18n from '../i18n';
import AppRouter from './AppRouter';

vi.mock('../firebase/registration', () => ({
  pushOptOutKey: (id) => `push-disabled:${id}`,
  registerBrowser: vi.fn(),
  revokeBrowserRegistration: vi.fn().mockResolvedValue(true),
}));

beforeEach(() => i18n.changeLanguage('en'));

afterEach(() => {
  cleanup();
  localStorage.clear();
  sessionStorage.clear();
  vi.restoreAllMocks();
});

async function submitLogin() {
  const button = await screen.findByRole('button', { name: 'Log in' });
  for (const [name, value] of [['email', 'user@example.test'], ['password', 'temporary-fixture-password']]) {
    const field = button.form.elements.namedItem(name);
    expect(field.value).toBe('');
    fireEvent.change(field, { target: { value } });
  }
  fireEvent.click(button);
}

function restrictedToken(role) {
  const exp = Math.floor(Date.now() / 1000) + 600;
  return `header.${btoa(JSON.stringify({ sub: 42, exp, roles: [role], must_change_password: true, session_version: 2 }))}.signature`;
}

function open(path) {
  function CurrentPath() {
    return <output aria-label="Current path">{useLocation().pathname}</output>;
  }

  render(<AuthProvider><MemoryRouter initialEntries={[path]} future={{ v7_startTransition: true, v7_relativeSplatPath: true }}>
    <AppRouter />
    <CurrentPath />
  </MemoryRouter></AuthProvider>);
}

it.each([
  ['SUPERVISOR', '/supervisor/evaluations', '/supervisor/settings/password'],
  ['TRAINEE', '/hr/interviews', '/trainee/settings/password'],
])('limits a %s with a temporary password to the password settings page', async (role, requested, expected) => {
  localStorage.setItem(ACCESS_TOKEN_KEY, restrictedToken(role));
  const get = vi.spyOn(api, 'get').mockResolvedValue({ status: 200, data: { minimum: 18 } });
  open(requested);

  expect(await screen.findByRole('heading', { name: 'Change password' })).toBeTruthy();
  expect(screen.getByLabelText('Current path').textContent).toBe(expected);
  expect(screen.getByText('Change your temporary password to continue, then sign in again with your new password.')).toBeTruthy();
  expect(screen.queryByRole('navigation')).toBeNull();
  expect(get.mock.calls.map(([path]) => path)).toEqual(['auth/password-policy']);
  expect(await screen.findByText(/Use at least 18 characters/)).toBeTruthy();

  fireEvent.click(screen.getByRole('button', { name: 'Log out' }));
  await screen.findByRole('button', { name: 'Log in' });
  expect(screen.getByLabelText('Current path').textContent).toBe('/login');
});

it('opens password settings right after login with a temporary password', async () => {
  vi.spyOn(api, 'post')
    .mockResolvedValueOnce({ data: { data: { token: restrictedToken('SUPERVISOR') } } })
    .mockResolvedValueOnce({ data: {} });
  open('/login');

  await submitLogin();

  expect(await screen.findByRole('heading', { name: 'Change password' })).toBeTruthy();
  expect(screen.getByLabelText('Current path').textContent).toBe('/supervisor/settings/password');

  for (const [label, value] of [
    ['Current password', 'temporary-fixture-password'],
    ['New password', 'Updated-fixture-password2'],
    ['Confirm new password', 'Updated-fixture-password2'],
  ]) {
    fireEvent.change(screen.getByLabelText(label, { exact: true }), { target: { value } });
  }
  fireEvent.click(screen.getByRole('button', { name: 'Update password' }));

  await screen.findByRole('button', { name: 'Log in' });
  expect(screen.getByLabelText('Current path').textContent).toBe('/login');
  expect(localStorage.getItem(ACCESS_TOKEN_KEY)).toBeNull();
});

it('keeps an exit survey session in surveys and allows logout', async () => {
  const claims = { sub: 42, exp: Math.floor(Date.now() / 1000) + 600, roles: ['TRAINEE'], survey_only: true };
  localStorage.setItem(ACCESS_TOKEN_KEY, `header.${btoa(JSON.stringify(claims))}.signature`);
  const get = vi.spyOn(api, 'get').mockResolvedValue({ data: { data: [] } });
  open('/trainee/announcements');

  expect(await screen.findByText('There are no surveys for you yet.')).toBeTruthy();
  expect(screen.getByLabelText('Current path').textContent).toBe('/trainee/surveys');
  expect(screen.queryByRole('link', { name: 'Announcements' })).toBeNull();
  expect(get.mock.calls.map(([path]) => path)).toEqual(['trainee/surveys']);

  fireEvent.click(screen.getByRole('button', { name: 'Log out' }));
  await screen.findByRole('button', { name: 'Log in' });
  expect(screen.getByLabelText('Current path').textContent).toBe('/login');
});

it('returns a trainee to the requested survey after sign-in', async () => {
  const claims = { sub: 42, exp: Math.floor(Date.now() / 1000) + 600, roles: ['TRAINEE'], survey_only: true };
  const token = `header.${btoa(JSON.stringify(claims))}.signature`;
  vi.spyOn(api, 'post').mockResolvedValue({ data: { data: { token } } });
  const get = vi.spyOn(api, 'get').mockResolvedValue({ data: { data: {
    title: 'Exit survey', status: 'open', participation_status: 'pending', questions: [],
  } } });
  open('/trainee/surveys/12');

  await submitLogin();
  expect(await screen.findByRole('heading', { name: 'Exit survey' })).toBeTruthy();
  expect(screen.getByLabelText('Current path').textContent).toBe('/trainee/surveys/12');
  expect(get.mock.calls.map(([path]) => path)).toEqual(['trainee/surveys/12']);
});

it.each(['logout', 'expiry'])('redirects the second tab on %s without treating Axios polling as activity', async (action) => {
  const now = Math.floor(Date.now() / 1000);
  const claims = { sub: 42, roles: ['SUPERVISOR'], iat: now, jti: 'shared-test', idle_seconds: 120,
    exp: now + 600, must_change_password: true };
  const token = `header.${btoa(JSON.stringify(claims))}.signature`;
  localStorage.setItem(ACCESS_TOKEN_KEY, token);
  vi.useFakeTimers();
  try {
    vi.setSystemTime(now * 1000);
    open('/supervisor/settings/password');
    const path = () => screen.getByLabelText('Current path').textContent;
    expect(path()).toBe('/supervisor/settings/password');
    act(() => vi.advanceTimersByTime(90000));
    const key = ACCESS_TOKEN_KEY + ':activity:shared-test';
    localStorage.setItem(key, String(Date.now()));
    fireEvent(window, new StorageEvent('storage', { key, newValue: String(Date.now()), storageArea: localStorage }));
    act(() => vi.advanceTimersByTime(119000));
    expect(path()).toBe('/supervisor/settings/password');
    // Exercise the real Axios interceptors, with a local response at the HTTP transport layer.
    await api.get('notification/unread-count', { adapter: async (config) => {
      expect(config.headers.get('Authorization')).toBe('Bearer ' + token);
      return { config, data: { data: 0 }, status: 200, headers: {}, statusText: 'OK' };
    } });
    expect(localStorage.getItem(key)).toBe(String((now + 90) * 1000));
    if (action === 'logout') {
      localStorage.removeItem(ACCESS_TOKEN_KEY);
      fireEvent(window, new StorageEvent('storage', { key: ACCESS_TOKEN_KEY, oldValue: token, storageArea: localStorage }));
    } else {
      act(() => vi.advanceTimersByTime(1000));
    }
    expect(localStorage.getItem(ACCESS_TOKEN_KEY)).toBeNull();
    expect(path()).toBe('/login');
  } finally {
    vi.useRealTimers();
  }
});
