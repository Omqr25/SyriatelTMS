import { act, cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { afterEach, expect, it, vi } from 'vitest';
import { MemoryRouter, Navigate, Route, Routes } from 'react-router-dom';
import { toast } from 'react-toastify';
import api, { ACCESS_TOKEN_KEY } from '../../Api/axios';
import { AuthProvider, useAuth } from '../../context/AuthContext';
import { revokeBrowserRegistration } from '../../firebase/registration';
import SettingsPage from './SettingsPage';

vi.mock('react-i18next', () => ({ useTranslation: () => ({ t: (key) => key, i18n: { language: 'en' } }) }));
vi.mock('react-toastify', () => ({ toast: { error: vi.fn(), success: vi.fn(), warning: vi.fn() } }));
vi.mock('../../firebase/registration', () => ({
  revokeBrowserRegistration: vi.fn().mockResolvedValue(true),
}));

afterEach(() => {
  cleanup();
  localStorage.clear();
  sessionStorage.clear();
  vi.restoreAllMocks();
  vi.clearAllMocks();
});

function session(role, userId = 42, sessionVersion = 2, key = 'original', required = false) {
  const expires = Math.floor(Date.now() / 1000) + 600;
  return `header.${btoa(JSON.stringify({ sub: userId, exp: expires, roles: [role], session_version: sessionVersion, must_change_password: required }))}.${key}`;
}

function showSettings(role, required = false) {
  const token = required ? session(role, 42, 2, 'original', true) : session(role);
  localStorage.setItem(ACCESS_TOKEN_KEY, token);
  sessionStorage.setItem(ACCESS_TOKEN_KEY, token);

  function ProtectedSettings() {
    const { user } = useAuth();
    return user ? <SettingsPage /> : <Navigate to="/login" replace />;
  }

  render(<AuthProvider><MemoryRouter initialEntries={['/settings/password']} future={{ v7_startTransition: true, v7_relativeSplatPath: true }}>
    <Routes>
      <Route path="/settings/password" element={<ProtectedSettings />} />
      <Route path="/login" element={<h1>Sign in</h1>} />
    </Routes>
  </MemoryRouter></AuthProvider>);
  return token;
}

it('keeps required password changes in the forced-change flow', () => {
  showSettings('HR', true);
  expect(screen.getByText('settings.passwordRequired')).toBeTruthy();
  expect(screen.queryByRole('link', { name: 'action.back' })).toBeNull();
});

function submitPassword() {
  for (const [label, password] of [
    ['settings.currentPassword', 'current-fixture-password'],
    ['settings.newPassword', 'Updated-fixture-password2'],
    ['settings.confirmPassword', 'Updated-fixture-password2'],
  ]) {
    fireEvent.change(screen.getByLabelText(label, { exact: true }), { target: { value: password } });
  }
  fireEvent.click(screen.getByRole('button', { name: 'settings.saveChanges' }));
}

it.each(['HR', 'SUPERVISOR', 'TRAINEE'])('signs out %s only after the password change succeeds', async (role) => {
  const token = showSettings(role);
  let finish;
  const change = vi.spyOn(api, 'post').mockReturnValue(new Promise((resolve) => { finish = resolve; }));
  const revoke = vi.spyOn(api, 'get').mockResolvedValue({ status: 200 });

  submitPassword();

  expect(localStorage.getItem(ACCESS_TOKEN_KEY)).toBe(token);
  expect(revoke).not.toHaveBeenCalled();
  expect(change).toHaveBeenCalledWith('auth/changePassword', {
    current_password: 'current-fixture-password',
    new_password: 'Updated-fixture-password2',
    new_password_confirmation: 'Updated-fixture-password2',
  }, { headers: { Authorization: `Bearer ${token}` } });

  await act(async () => { finish({ data: {} }); });

  expect(screen.getByRole('heading', { name: 'Sign in' })).toBeTruthy();
  expect(localStorage.getItem(ACCESS_TOKEN_KEY)).toBeNull();
  expect(sessionStorage.getItem(ACCESS_TOKEN_KEY)).toBeNull();
  expect(toast.success).toHaveBeenCalledWith('settings.success');
  expect(revokeBrowserRegistration).toHaveBeenCalledWith(token, { serverRevoked: true });
  expect(revoke).not.toHaveBeenCalled();
});

it('keeps the session when the current password is rejected', async () => {
  const token = showSettings('HR');
  vi.spyOn(api, 'post').mockRejectedValue({ response: { data: { errors: { current_password: ['Incorrect'] } } } });
  const revoke = vi.spyOn(api, 'get');

  submitPassword();

  await waitFor(() => expect(screen.getByRole('alert').textContent).toBe('settings.validation.currentIncorrect'));
  expect(localStorage.getItem(ACCESS_TOKEN_KEY)).toBe(token);
  expect(sessionStorage.getItem(ACCESS_TOKEN_KEY)).toBe(token);
  expect(revoke).not.toHaveBeenCalled();
  expect(toast.success).not.toHaveBeenCalled();
});

it.each([['another account', 10, 2], ['a new login for the same account', 42, 3]])('preserves %s after the earlier password change succeeds', async (_label, userId, version) => {
  showSettings('HR');
  const replacement = session('HR', userId, version, 'replacement');
  let finish;
  vi.spyOn(api, 'post').mockReturnValue(new Promise((resolve) => { finish = resolve; }));
  const revoke = vi.spyOn(api, 'get');
  submitPassword();
  localStorage.setItem(ACCESS_TOKEN_KEY, replacement);

  await act(async () => { finish({ data: {} }); });

  expect(localStorage.getItem(ACCESS_TOKEN_KEY)).toBe(replacement);
  expect(sessionStorage.getItem(ACCESS_TOKEN_KEY)).toBeNull();
  expect(revoke).not.toHaveBeenCalled();
  expect(toast.success).not.toHaveBeenCalled();
});

it('clears a replacement token issued for the same account before the password change', async () => {
  const original = showSettings('HR');
  const replacement = session('HR', 42, 2, 'replacement');
  let finish;
  vi.spyOn(api, 'post').mockReturnValue(new Promise((resolve) => { finish = resolve; }));
  submitPassword();
  localStorage.setItem(ACCESS_TOKEN_KEY, replacement);
  fireEvent(window, new StorageEvent('storage', { key: ACCESS_TOKEN_KEY, oldValue: original, newValue: replacement, storageArea: localStorage }));

  await act(async () => { finish({ data: {} }); });

  expect(screen.getByRole('heading', { name: 'Sign in' })).toBeTruthy();
  expect(localStorage.getItem(ACCESS_TOKEN_KEY)).toBeNull();
  expect(revokeBrowserRegistration).toHaveBeenCalledWith(replacement, { serverRevoked: true });
});

it('shows one safe 503 notification and preserves the session and password form', async () => {
  const token = showSettings('HR');
  vi.spyOn(api, 'post').mockRejectedValue({ response: { status: 503, data: { message: 'internal' } } });
  submitPassword();

  await waitFor(() => expect(toast.error).toHaveBeenCalledWith('settings.failure'));
  expect(toast.error).toHaveBeenCalledTimes(1);
  expect(toast.success).not.toHaveBeenCalled();
  expect(screen.queryByRole('alert')).toBeNull();
  expect(screen.getAllByDisplayValue('Updated-fixture-password2')).toHaveLength(2);
  expect(localStorage.getItem(ACCESS_TOKEN_KEY)).toBe(token);
  expect(revokeBrowserRegistration).not.toHaveBeenCalled();
});
