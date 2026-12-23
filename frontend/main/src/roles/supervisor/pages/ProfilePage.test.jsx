import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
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
  const edit = await screen.findByRole('button', { name: 'تعديل المسمى الوظيفي' });
  expect(screen.queryByRole('textbox')).toBeNull();
  const card = edit.closest('dd');
  expect(card.textContent).toBe('غير متاح');
  for (const value of ['مهندس شبكات', '']) {
    fireEvent.click(edit);
    const title = screen.getByRole('textbox', { name: 'المسمى الوظيفي' });
    expect(document.activeElement).toBe(title);
    expect(title.value).toBe(value ? '' : 'مهندس شبكات');
    fireEvent.change(title, { target: { value } });
    fireEvent.click(screen.getByRole('button', { name: 'حفظ البيانات' }));
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    expect(api.patch).toHaveBeenLastCalledWith('supervisor/profile', { job_title: value || null });
    expect(card.textContent).toBe(value || 'غير متاح');
  }
});

it('shows the saved title and preserves edits when saving fails', async () => {
  await i18n.changeLanguage('en');
  api.get.mockResolvedValue({ data: { data: { work_information: { job_title: 'Engineer' } } } });
  api.patch.mockRejectedValue(new Error('offline'));
  render(<MemoryRouter><ProfilePage /></MemoryRouter>);
  expect(await screen.findByText('Engineer')).toBeTruthy();
  fireEvent.click(screen.getByRole('button', { name: 'Edit job title' }));
  const title = screen.getByRole('textbox', { name: 'Job title' });
  expect(title.value).toBe('Engineer');
  fireEvent.change(title, { target: { value: 'Lead' } });
  fireEvent.click(screen.getByRole('button', { name: 'Save' }));
  await screen.findByText('Could not save your job title. Try again.');
  expect(title.value).toBe('Lead');
  fireEvent.click(screen.getByRole('button', { name: 'Cancel' }));
  expect(screen.queryByRole('textbox')).toBeNull();
  expect(screen.getByText('Engineer')).toBeTruthy();
});
