import { toast } from 'react-toastify';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { afterEach, expect, it, vi } from 'vitest';
import api, { ACCESS_TOKEN_KEY } from '../../Api/axios';
import { AuthProvider, useAuth } from '../../context/AuthContext';
import { revokeBrowserRegistration } from '../../firebase/registration';
import PasswordRecoveryPage from './PasswordRecoveryPage';

vi.mock('react-i18next', () => ({ useTranslation: () => ({ t: (key) => key }) }));
vi.mock('react-toastify', () => ({ toast: { error: vi.fn(), success: vi.fn() } }));
vi.mock('../../firebase/registration', () => ({ revokeBrowserRegistration: vi.fn() }));

afterEach(() => {
  cleanup();
  localStorage.clear();
  sessionStorage.clear();
  vi.restoreAllMocks();
  vi.clearAllMocks();
});

function showRecovery(userId = 42, activation = false) {
  const exp = Math.floor(Date.now() / 1000) + 600;
  const token = `header.${btoa(JSON.stringify({ sub: userId, exp, roles: ['HR'], session_version: 2 }))}.signature`;
  localStorage.setItem(ACCESS_TOKEN_KEY, token);
  sessionStorage.setItem(ACCESS_TOKEN_KEY, token);

  function Login() {
    const { user } = useAuth();
    return <h1>{user ? 'Active session' : 'Sign in'}</h1>;
  }

  render(<AuthProvider><MemoryRouter initialEntries={['/reset-password?token=reset-fixture&email=person%40example.test' + (activation ? '&activate=1' : '')]}
    future={{ v7_startTransition: true, v7_relativeSplatPath: true }}>
    <Routes>
      <Route path="/reset-password" element={<PasswordRecoveryPage reset />} />
      <Route path="/login" element={<Login />} />
    </Routes>
  </MemoryRouter></AuthProvider>);
  return token;
}

function submitReset() {
  for (const label of ['recovery.newPassword', 'recovery.confirmPassword']) {
    fireEvent.change(screen.getByLabelText(label), { target: { value: 'updated-fixture-password2' } });
  }
  fireEvent.click(screen.getByRole('button', { name: 'recovery.resetSubmit' }));
}

it('clears the reset account and redirects to login after the reset succeeds', async () => {
  const token = showRecovery();
  vi.spyOn(api, 'post').mockResolvedValue({ data: { data: { user_id: 42, session_version: 3 } } });
  submitReset();

  expect(await screen.findByRole('heading', { name: 'Sign in' })).toBeTruthy();
  expect(localStorage.getItem(ACCESS_TOKEN_KEY)).toBeNull();
  expect(sessionStorage.getItem(ACCESS_TOKEN_KEY)).toBeNull();
  expect(revokeBrowserRegistration).toHaveBeenCalledWith(token, { serverRevoked: true });
});

it('preserves the current session when resetting a different account', async () => {
  const token = showRecovery(10);
  vi.spyOn(api, 'post').mockResolvedValue({ data: { data: { user_id: 42, session_version: 3 } } });
  submitReset();

  expect(await screen.findByRole('heading', { name: 'Active session' })).toBeTruthy();
  expect(localStorage.getItem(ACCESS_TOKEN_KEY)).toBe(token);
  expect(sessionStorage.getItem(ACCESS_TOKEN_KEY)).toBe(token);
  expect(revokeBrowserRegistration).not.toHaveBeenCalled();
});

it('keeps the active session and the reset form when the reset fails', async () => {
  const token = showRecovery();
  vi.spyOn(api, 'post').mockRejectedValue({ response: { data: { message: 'Invalid reset token' } } });
  submitReset();

  expect((await screen.findByRole('alert')).textContent).toBe('Invalid reset token');
  expect(localStorage.getItem(ACCESS_TOKEN_KEY)).toBe(token);
  expect(sessionStorage.getItem(ACCESS_TOKEN_KEY)).toBe(token);
  expect(revokeBrowserRegistration).not.toHaveBeenCalled();
});

it('offers account activation without consuming the link on page load', async () => {
  const post = vi.spyOn(api, 'post').mockResolvedValue({ data: { data: { user_id: 42, session_version: 3 } } });
  showRecovery(42, true);
  expect(screen.getByRole('heading', { name: 'recovery.activateTitle' })).toBeTruthy();
  expect(post).not.toHaveBeenCalled();
  for (const label of ['recovery.newPassword', 'recovery.confirmPassword']) {
    fireEvent.change(screen.getByLabelText(label), { target: { value: 'chosen-password2' } });
  }
  fireEvent.click(screen.getByRole('button', { name: 'recovery.activateSubmit' }));
  expect(await screen.findByRole('heading', { name: 'Sign in' })).toBeTruthy();
  expect(post).toHaveBeenCalledWith('auth/reset-password', {
    email: 'person@example.test', token: 'reset-fixture',
    password: 'chosen-password2', password_confirmation: 'chosen-password2',
  });
});

it.each(['token=only-token', 'email=person%40example.test'])(
  'blocks an incomplete activation link with %s before submission',
  (query) => {
    render(<AuthProvider><MemoryRouter initialEntries={['/reset-password?activate=1&' + query]}
      future={{ v7_startTransition: true, v7_relativeSplatPath: true }}>
      <PasswordRecoveryPage reset />
    </MemoryRouter></AuthProvider>);
    expect(screen.getByRole('alert').textContent).toBe('recovery.invalidLink');
    expect(screen.queryByRole('button', { name: 'recovery.activateSubmit' })).toBeNull();
  },
);

it('keeps the activation email read-only and blocks mismatched passwords locally', () => {
  const session = showRecovery(42, true);
  expect(screen.getByDisplayValue('person@example.test').readOnly).toBe(true);
  fireEvent.change(screen.getByLabelText('recovery.newPassword'), { target: { value: 'chosen-password2' } });
  fireEvent.change(screen.getByLabelText('recovery.confirmPassword'), { target: { value: 'different-password' } });
  fireEvent.click(screen.getByRole('button', { name: 'recovery.activateSubmit' }));
  expect(screen.getByRole('alert').textContent).toBe('recovery.passwordMismatch');
  expect(localStorage.getItem(ACCESS_TOKEN_KEY)).toBe(session);
});

it('shows one safe 503 notification and preserves the session and password form', async () => {
  const token = showRecovery();
  vi.spyOn(api, 'post').mockRejectedValue({ response: { status: 503, data: { message: 'internal' } } });
  submitReset();

  await waitFor(() => expect(toast.error).toHaveBeenCalledWith('recovery.resetFailed'));
  expect(toast.error).toHaveBeenCalledTimes(1);
  expect(toast.success).not.toHaveBeenCalled();
  expect(screen.queryByRole('alert')).toBeNull();
  expect(screen.getAllByDisplayValue('updated-fixture-password2')).toHaveLength(2);
  expect(localStorage.getItem(ACCESS_TOKEN_KEY)).toBe(token);
  expect(revokeBrowserRegistration).not.toHaveBeenCalled();
});
