import { afterEach, expect, it, vi } from 'vitest';
import { ACCESS_TOKEN_KEY } from '../Api/axios';
import { revokeNotificationTokenApi } from '../Api/notificationApi';
import { deleteBrowserToken } from './firebase';
import { revokeBrowserRegistration } from './registration';

vi.mock('../Api/notificationApi', () => ({ registerNotificationTokenApi: vi.fn(), revokeNotificationTokenApi: vi.fn() }));
vi.mock('./firebase', () => ({ deleteBrowserToken: vi.fn(), requestForToken: vi.fn() }));

const registrationKey = 'syriatel-tms:push-device';

afterEach(() => {
  localStorage.clear();
  vi.unstubAllGlobals();
  vi.resetAllMocks();
});

function session(version) {
  return `header.${btoa(JSON.stringify({ sub: 42, session_version: version }))}.signature`;
}

it('removes the local push registration after server-side revocation without reusing the revoked bearer', async () => {
  localStorage.setItem(registrationKey, JSON.stringify({ userId: '42', token: 'fixture-device-token' }));
  const deleteCache = vi.fn().mockResolvedValue(true);
  vi.stubGlobal('caches', { delete: deleteCache });
  deleteBrowserToken.mockResolvedValue(true);

  await expect(revokeBrowserRegistration(session(2), { serverRevoked: true })).resolves.toBe(true);

  expect(localStorage.getItem(registrationKey)).toBeNull();
  expect(deleteCache).toHaveBeenCalledWith('syriatel-tms-push-owner');
  expect(deleteBrowserToken).toHaveBeenCalledOnce();
  expect(revokeNotificationTokenApi).not.toHaveBeenCalled();
});

it('preserves the push registration when the same account has established a replacement session', async () => {
  const registration = JSON.stringify({ userId: '42', token: 'new-fixture-device-token' });
  localStorage.setItem(registrationKey, registration);
  localStorage.setItem(ACCESS_TOKEN_KEY, session(3));

  await expect(revokeBrowserRegistration(session(2), { serverRevoked: true })).resolves.toBe(true);

  expect(localStorage.getItem(registrationKey)).toBe(registration);
  expect(deleteBrowserToken).not.toHaveBeenCalled();
  expect(revokeNotificationTokenApi).not.toHaveBeenCalled();
});
