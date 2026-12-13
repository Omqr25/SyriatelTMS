import { expect, it } from 'vitest';
import { apiBaseUrl } from '../../../apiBaseUrl.mjs';

it('requires HTTPS in production for both the portal and API', () => {
  for (const value of ['http://api.example.test/api/v1', 'http://localhost/api/v1', '//example.test/api/v1', '/x/..//example.test/api/v1', 'https://user:pass@example.test/api/v1']) {
    expect(() => apiBaseUrl(value, true, 'https:')).toThrow();
  }
  expect(() => apiBaseUrl('/api/v1', true, 'http:')).toThrow();
  expect(apiBaseUrl('/api/v1', true, 'https:')).toBe('/api/v1');
  expect(apiBaseUrl('https://api.example.test/api/v1', true, 'https:')).toBe('https://api.example.test/api/v1');
  expect(apiBaseUrl('http://localhost:8000/api/v1', false, 'http:')).toBe('http://localhost:8000/api/v1');
});
