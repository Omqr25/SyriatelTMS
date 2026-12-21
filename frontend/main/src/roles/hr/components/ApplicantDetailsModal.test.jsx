import React from 'react';
import { render, screen, cleanup } from '@testing-library/react';
import { afterEach, expect, it, vi } from 'vitest';
import { MemoryRouter } from 'react-router-dom';
import ApplicantDetailsModal from './ApplicantDetailsModal';
vi.mock('react-i18next', () => ({
  useTranslation: () => ({ t: (key, options) => options?.ns === 'trainee' ? `trainee:${key}` : key }),
}));
vi.mock('../../../components/ui/Modal', () => ({ default: ({ children }) => <div>{children}</div> }));
vi.mock('./StatusBadge', () => ({ default: () => null }));
afterEach(cleanup);

it.each([false, true])('shows the birth date and its empty state with readOnly=%s', (readOnly) => {
  const modal = (birth_date) => (
    <MemoryRouter>
      <ApplicantDetailsModal applicant={{ full_name: 'Applicant', birth_date }} readOnly={readOnly} />
    </MemoryRouter>
  );
  const { rerender } = render(modal('1998-01-01'));
  const birthDate = () => screen.getByText('trainee:profile.birthDate').nextElementSibling.textContent;
  expect(birthDate()).toBe('1998-01-01');
  rerender(modal(null));
  expect(birthDate()).toBe('—');
});

it.each(['pending', 'assigned', 'qualified', 'for interview', 'interviewed', 'accepted', 'active', 'rejected', 'completed', 'fired'])('shows only permitted modal actions for %s', (status) => {
  render(<MemoryRouter><ApplicantDetailsModal applicant={{ status, full_name: 'Applicant', birth_date: '1998-01-01', submission_date: '2026-11-17' }} onClose={() => {}} onAssign={() => {}} onSchedule={() => {}} /></MemoryRouter>);
  expect(!!screen.queryByRole('button', { name: 'applicants.scheduleInterview' })).toBe(status === 'qualified');
  expect(!!screen.queryByRole('button', { name: 'applicants.assignToDept' })).toBe(status === 'pending');
  if (status === 'active') expect(screen.getByRole('link').getAttribute('href')).toBe('/hr/trainees');
});

it.each(['pending', 'qualified', 'accepted', 'active'])('keeps the same grid and hides HR actions when reading a %s applicant', (status) => {
  const applicant = { id: 1, status, full_name: 'Applicant' };
  const modal = (readOnly) => (
    <MemoryRouter>
      <ApplicantDetailsModal applicant={applicant} readOnly={readOnly} extraDetails={<p>Submitted answer</p>} />
    </MemoryRouter>
  );
  const { container, rerender } = render(modal(false));
  const grid = container.querySelector('dl').className;
  rerender(modal(true));
  expect(container.querySelector('dl').className).toBe(grid);
  expect(screen.getByText('Submitted answer')).toBeTruthy();
  expect(screen.getByRole('button', { name: 'label.cv' }).disabled).toBe(false);
  expect(screen.queryByText('applicants.assignToDept')).toBeNull();
  expect(screen.queryByText('applicants.scheduleInterview')).toBeNull();
  expect(screen.queryByRole('link')).toBeNull();
});
