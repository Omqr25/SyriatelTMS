import { act, cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { getAllInterviewApi, getInterviewFeedback } from '../../Api/HrApi/interviewApi';
import { acceptApplicant } from '../../Api/HrApi/applicantsApi';
import { getMyInterview, SetInterviewResult } from '../../Api/SupervisorApi/supervisorApi';
import HrInterviews from '../../roles/hr/pages/InterviewsPage';
import SupervisorInterviews from '../../roles/supervisor/pages/InterviewsPage';
import i18n from '../../i18n';

vi.mock('../../Api/HrApi/interviewApi');
vi.mock('../../Api/HrApi/applicantsApi');
vi.mock('../../Api/SupervisorApi/supervisorApi');

const context = {
  interviewer_name: 'Sample Supervisor', department: 'Engineering', applicant_name: 'Sample Applicant',
  university: 'Sample University', specialization: 'Software', interview_date: '2026-12-01',
};
const interview = {
  id: 21, application: { id: 4, full_name: context.applicant_name, status: 'for interview' },
  evaluation_context: context, time: '26-12-01 10:00', starts_at: '2026-12-01T10:00:00+03:00', location: 'HQ',
};
const feedback = {
  interviewer_position: 'Team lead', strengths: 'Clear explanation', weaknesses: 'Limited practice',
  recommendation: 'accepted', reason: 'Strong fundamentals', hosting_entities: ['Network Operations'],
};

beforeEach(async () => {
  vi.resetAllMocks();
  await i18n.changeLanguage('en');
});

afterEach(() => {
  cleanup();
  vi.useRealTimers();
});

it('keeps evaluation closed until the scheduled start, then enables it without reloading', async () => {
  vi.useFakeTimers();
  vi.setSystemTime(new Date('2026-12-01T06:59:59.000Z'));
  getMyInterview.mockResolvedValue({ data: [interview] });
  await act(async () => { render(<SupervisorInterviews />); });

  const action = { name: 'Evaluate interview for Sample Applicant' };
  expect(screen.getByText('Evaluation opens at the scheduled start time.')).toBeTruthy();
  expect(screen.queryByRole('button', action)).toBeNull();
  await act(async () => { await vi.advanceTimersByTimeAsync(999); });
  expect(screen.queryByRole('button', action)).toBeNull();
  await act(async () => { await vi.advanceTimersByTimeAsync(1); });

  fireEvent.click(screen.getByRole('button', action));
  expect(screen.getByRole('dialog')).toBeTruthy();
  expect(getMyInterview).toHaveBeenCalledOnce();
  expect(SetInterviewResult).not.toHaveBeenCalled();
});

it('opens the form with a valid typed rating and keeps it available after a save error', async () => {
  vi.setSystemTime(new Date('2026-12-01T07:01:00Z'));
  getMyInterview.mockResolvedValue({ data: [interview] });
  SetInterviewResult.mockRejectedValueOnce({ response: { data: { errors: { 'feedback.reason': ['Please review the reason.'] } } } });
  SetInterviewResult.mockResolvedValueOnce({ data: { ...interview, application: { ...interview.application, status: 'interviewed' } } });
  render(<SupervisorInterviews />);

  fireEvent.click(await screen.findByRole('button', { name: 'Evaluate interview for Sample Applicant' }));
  const dialog = within(screen.getByRole('dialog'));
  const rating = dialog.getByRole('textbox', { name: 'Rating (%)' });
  expect(document.activeElement).toBe(rating);
  const next = dialog.getByRole('button', { name: 'Open evaluation form' });
  expect(dialog.queryByRole('spinbutton')).toBeNull();
  expect(dialog.queryByRole('button', { name: 'Save' })).toBeNull();
  fireEvent.change(rating, { target: { value: '101' } });
  fireEvent.click(next);
  expect(dialog.getByRole('alert').textContent).toMatch(/from 0 to 100/);
  fireEvent.change(rating, { target: { value: '٨٨٫٥' } });
  expect(dialog.queryByRole('textbox', { name: 'Strengths' })).toBeNull();
  fireEvent.click(next);
  expect(document.activeElement).toBe(dialog.getByRole('textbox', { name: 'Interviewer position' }));
  expect(SetInterviewResult).not.toHaveBeenCalled();
  expect(dialog.getByText('Sample University')).toBeTruthy();
  expect(dialog.getByText('2026-12-01')).toBeTruthy();
  expect(dialog.queryByRole('textbox', { name: /notes/i })).toBeNull();

  for (const [label, value] of [
    ['Interviewer position', 'Team lead'], ['Strengths', 'Clear explanation'],
    ['Weaknesses', 'Limited practice'], ['Reason for the recommendation', 'Strong fundamentals'],
  ]) {
    fireEvent.change(dialog.getByRole('textbox', { name: label }), { target: { value } });
  }
  fireEvent.click(dialog.getByRole('radio', { name: 'Recommend for training' }));
  const tour = dialog.getByRole('checkbox', { name: /tour all units/i });
  fireEvent.click(tour);
  expect(dialog.queryByRole('textbox', { name: 'Unit or section 1' })).toBeNull();
  fireEvent.click(tour);
  fireEvent.change(dialog.getByRole('textbox', { name: 'Unit or section 1' }), { target: { value: 'Network Operations' } });

  fireEvent.click(dialog.getByRole('button', { name: 'Save' }));
  expect((await dialog.findByRole('alert')).textContent).toBe('Please review the reason.');
  expect(dialog.getByRole('textbox', { name: 'Strengths' }).value).toBe('Clear explanation');
  fireEvent.click(dialog.getByRole('button', { name: 'Save' }));
  await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
  expect(SetInterviewResult).toHaveBeenLastCalledWith(21, { evaluation: 88.5, feedback }, 'en');
  expect(screen.queryByRole('button', { name: 'Evaluate interview for Sample Applicant' })).toBeNull();
});

it('opens the read-only evaluation from the HR link and keeps the final acceptance action', async () => {
  const row = { id: 4, interview_id: 21, name: context.applicant_name, evaluation: '88.50', status: 'interviewed' };
  getAllInterviewApi.mockResolvedValue({ data: [row] });
  getInterviewFeedback.mockResolvedValue({ evaluation: '88.50', feedback: { ...context, ...feedback, tour_all_units: false } });
  acceptApplicant.mockResolvedValue({ message: 'Accepted' });
  render(<MemoryRouter initialEntries={['/hr/interviews?feedback=21']}>
    <HrInterviews />
  </MemoryRouter>);

  const review = within(screen.getByRole('dialog'));
  await review.findByText('Clear explanation');
  expect(review.getByText('Network Operations')).toBeTruthy();
  expect(review.queryByRole('textbox')).toBeNull();
  expect(getInterviewFeedback).toHaveBeenCalledWith('21', expect.any(AbortSignal), 'en');
  fireEvent.click(review.getByRole('button', { name: 'Close' }));
  fireEvent.click(await screen.findByRole('button', { name: 'Final accept' }));
  await waitFor(() => expect(acceptApplicant).toHaveBeenCalledWith(4));
});
