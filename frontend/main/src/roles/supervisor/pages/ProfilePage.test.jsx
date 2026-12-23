import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { afterEach, expect, it, vi } from 'vitest';
import api from '../../../Api/axios';
import i18n from '../../../i18n';
import ProfilePage from './ProfilePage';

vi.mock('../../../Api/axios', () => ({ default: { get: vi.fn(), patch: vi.fn() } }));
vi.mock('../../../features/account/ProfilePhotoEditor', () => ({ default: ({ children }) => children }));

afterEach(() => {
  cleanup();
  vi.resetAllMocks();
});

it('saves and clears an optional supervisor job title in Arabic', async () => {
  await i18n.changeLanguage('ar');
  api.get.mockResolvedValue({ data: { data: { work_information: { job_title: null } } } });
  api.patch.mockImplementation((_, body) => Promise.resolve({ data: { data: body } }));
  render(<MemoryRouter><ProfilePage /></MemoryRouter>);
  const title = await screen.findByRole('textbox', { name: 'المسمى الوظيفي' });
  const save = screen.getByRole('button', { name: 'حفظ البيانات' });
  expect(title.value).toBe('');
  expect(save.disabled).toBe(true);
  for (const value of ['مهندس شبكات', '']) {
    fireEvent.change(title, { target: { value } });
    fireEvent.click(save);
    await screen.findByText('تم حفظ المسمى الوظيفي.');
    expect(api.patch).toHaveBeenLastCalledWith('supervisor/profile', { job_title: value || null });
    expect(title.value).toBe(value);
  }
});

it('shows the saved title and preserves edits when saving fails', async () => {
  await i18n.changeLanguage('en');
  api.get.mockResolvedValue({ data: { data: { work_information: { job_title: 'Engineer' } } } });
  api.patch.mockRejectedValue(new Error('offline'));
  render(<MemoryRouter><ProfilePage /></MemoryRouter>);
  const title = await screen.findByRole('textbox', { name: 'Job title' });
  expect(title.value).toBe('Engineer');
  fireEvent.change(title, { target: { value: 'Lead' } });
  fireEvent.click(screen.getByRole('button', { name: 'Save' }));
  await screen.findByRole('alert');
  expect(title.value).toBe('Lead');
});
