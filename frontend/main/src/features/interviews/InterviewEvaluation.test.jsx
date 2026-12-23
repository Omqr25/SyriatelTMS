import { act, cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { getAllInterviewApi, getInterviewFeedback, rescheduleInterviewApi, cancelInterviewApi } from '../../Api/HrApi/interviewApi';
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
  strengths: 'Clear explanation', weaknesses: 'Limited practice',
  recommendation: 'accepted', reason: 'Strong fundamentals', hosting_entities: ['Network Operations'],
};
const acceptAction = { name: 'Recommend accepting Sample Applicant' };
const rejectAction = { name: 'Recommend rejecting Sample Applicant' };

beforeEach(async () => {
  vi.resetAllMocks();
  await i18n.changeLanguage('en');
});

afterEach(() => {
  cleanup();
  vi.useRealTimers();
});

it('keeps both recommendations unavailable until the interview starts', async () => {
  vi.useFakeTimers();
  vi.setSystemTime(new Date('2026-12-01T06:59:59.000Z'));
  getMyInterview.mockResolvedValue({ data: [interview] });
  await act(async () => {
    render(<MemoryRouter initialEntries={[`/supervisor/interviews?record=${interview.id}`]}><SupervisorInterviews /></MemoryRouter>);
  });
  expect(document.activeElement.textContent).toBe(interview.application.full_name);

  expect(screen.getByText('Evaluation opens at the scheduled start time.')).toBeTruthy();
  expect(screen.queryByRole('button', acceptAction)).toBeNull();
  expect(screen.queryByRole('button', rejectAction)).toBeNull();
  await act(async () => { await vi.advanceTimersByTimeAsync(999); });
  expect(screen.queryByRole('button', acceptAction)).toBeNull();
  expect(screen.queryByRole('button', rejectAction)).toBeNull();
  await act(async () => { await vi.advanceTimersByTimeAsync(1); });

  expect(screen.getByRole('button', acceptAction)).toBeTruthy();
  fireEvent.click(screen.getByRole('button', rejectAction));
  expect(screen.getByRole('dialog')).toBeTruthy();
  expect(getMyInterview).toHaveBeenCalledOnce();
  expect(SetInterviewResult).not.toHaveBeenCalled();
});

it('opens the form with a valid typed rating and keeps it available after a save error', async () => {
  vi.setSystemTime(new Date('2026-12-01T07:01:00Z'));
  getMyInterview.mockResolvedValue({ data: [
    { ...interview, evaluation_context: { ...context, interviewer_position: 'Network engineer' } },
  ] });
  SetInterviewResult.mockRejectedValueOnce({ response: { data: { errors: { 'feedback.reason': ['Please review the reason.'] } } } });
  SetInterviewResult.mockResolvedValueOnce({ data: { ...interview, evaluation: '88.50', feedback: { ...context, interviewer_position: 'Network engineer', ...feedback }, application: { ...interview.application, status: 'interviewed' } } });
  render(<MemoryRouter><SupervisorInterviews /></MemoryRouter>);

  fireEvent.click(await screen.findByRole('button', acceptAction));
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
  expect(document.activeElement).toBe(dialog.getByRole('textbox', { name: 'Strengths' }));
  expect(dialog.queryByRole('textbox', { name: 'Interviewer position' })).toBeNull();
  expect(dialog.getByText('Interviewer position').nextElementSibling.textContent).toBe('Network engineer');
  expect(SetInterviewResult).not.toHaveBeenCalled();
  expect(dialog.getByText('Sample University')).toBeTruthy();
  expect(dialog.getByText('2026-12-01')).toBeTruthy();
  expect(dialog.queryByRole('textbox', { name: /notes/i })).toBeNull();

  for (const [label, value] of [
    ['Strengths', 'Clear explanation'],
    ['Weaknesses', 'Limited practice'], ['Reason for the recommendation', 'Strong fundamentals'],
  ]) {
    fireEvent.change(dialog.getByRole('textbox', { name: label }), { target: { value } });
  }
  expect(dialog.getByRole('radio', { name: 'Recommend for training' }).checked).toBe(true);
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
  expect(screen.queryByRole('button', acceptAction)).toBeNull();
  expect(screen.queryByRole('button', rejectAction)).toBeNull();
  fireEvent.click(screen.getByRole('button', { name: 'View evaluation' }));
  expect(screen.getByText('88.50')).toBeTruthy();
  expect(screen.getByText(feedback.reason)).toBeTruthy();
  expect(screen.queryByRole('button', { name: 'Save' })).toBeNull();
});

it('opens rejection as a draft and only submits it with the completed evaluation', async () => {
  vi.setSystemTime(new Date('2026-12-01T07:01:00Z'));
  const next = { ...interview, id: 22, application: { ...interview.application, full_name: 'Next Applicant' } };
  getMyInterview.mockResolvedValue({ data: [interview, next] });
  SetInterviewResult.mockResolvedValue({ data: { ...interview, evaluation: 40, feedback: { interviewer_position: 'Team lead' }, application: { ...interview.application, status: 'interviewed' } } });
  render(<MemoryRouter><SupervisorInterviews /></MemoryRouter>);

  const reject = await screen.findByRole('button', rejectAction);
  fireEvent.click(reject);
  fireEvent.click(screen.getByRole('button', { name: 'Close' }));
  expect(screen.queryByRole('dialog')).toBeNull();
  expect(SetInterviewResult).not.toHaveBeenCalled();

  fireEvent.click(reject);
  const dialog = within(screen.getByRole('dialog'));
  fireEvent.change(dialog.getByRole('textbox', { name: 'Rating (%)' }), { target: { value: '40' } });
  fireEvent.click(dialog.getByRole('button', { name: 'Open evaluation form' }));
  expect(dialog.getByRole('radio', { name: 'Do not recommend for training' }).checked).toBe(true);
  expect(dialog.queryByRole('checkbox', { name: /tour all units/i })).toBeNull();

  const save = dialog.getByRole('button', { name: 'Save' });
  fireEvent.click(save);
  expect(SetInterviewResult).not.toHaveBeenCalled();
  for (const [label, value] of [
    ['Interviewer position', 'Team lead'], ['Strengths', 'Clear explanation'],
    ['Weaknesses', 'Limited practice'], ['Reason for the recommendation', 'Needs more practice'],
  ]) {
    fireEvent.change(dialog.getByRole('textbox', { name: label }), { target: { value } });
  }
  expect(SetInterviewResult).not.toHaveBeenCalled();
  fireEvent.click(save);
  await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
  expect(SetInterviewResult).toHaveBeenCalledOnce();
  expect(SetInterviewResult).toHaveBeenCalledWith(21, {
    evaluation: 40,
    feedback: {
      interviewer_position: 'Team lead', strengths: 'Clear explanation', weaknesses: 'Limited practice',
      recommendation: 'not_accepted', reason: 'Needs more practice',
    },
  }, 'en');

  fireEvent.click(screen.getByRole('button', { name: 'Recommend accepting Next Applicant' }));
  fireEvent.change(screen.getByRole('textbox', { name: 'Rating (%)' }), { target: { value: '81' } });
  fireEvent.click(screen.getByRole('button', { name: 'Open evaluation form' }));
  expect(screen.getByText('Team lead')).toBeTruthy();
  expect(screen.queryByRole('textbox', { name: 'Interviewer position' })).toBeNull();
});

it('opens the read-only evaluation from the HR link and keeps the final acceptance action', async () => {
  const row = { id: 4, interview_id: 21, name: context.applicant_name, evaluation: '88.50', status: 'interviewed' };
  getAllInterviewApi.mockResolvedValue({ data: [row] });
  getInterviewFeedback.mockResolvedValue({ evaluation: '88.50', feedback: { ...context, interviewer_position: 'Network engineer', ...feedback, tour_all_units: false } });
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

it('prefills the pending appointment, keeps edits on conflict and refreshes after saving', async () => {
  vi.setSystemTime(new Date('2026-12-01T07:00:00Z'));
  const row = {
    id: 4, name: context.applicant_name, status: 'for interview', interview_id: 21,
    supervisor: { id: 7, name: context.interviewer_name }, time: '26-12-02 10:00',
    starts_at: '2026-12-02T10:00:00+03:00', duration_minutes: 60, schedule_version: 0, location: 'HQ',
  };
  getAllInterviewApi.mockResolvedValueOnce({ data: [row] })
    .mockResolvedValueOnce({ data: [{ ...row, time: '26-12-02 11:00', starts_at: '2026-12-02T11:00:00+03:00', schedule_version: 1 }] });
  rescheduleInterviewApi.mockRejectedValueOnce({ response: { data: { message: 'Supervisor has another interview.' } } })
    .mockResolvedValueOnce({ data: {} });
  render(<MemoryRouter><HrInterviews /></MemoryRouter>);

  fireEvent.click(await screen.findByRole('button', { name: 'Reschedule' }));
  const dialog = within(screen.getByRole('dialog'));
  expect(dialog.getByLabelText('Interview date').value).toBe('2026-12-02');
  const time = dialog.getByLabelText('Interview time');
  expect(time.value).toBe('10:00');
  const save = dialog.getByRole('button', { name: 'Save updated appointment' });
  fireEvent.change(time, { target: { value: '11:00' } });
  fireEvent.click(save);
  await dialog.findByText('Supervisor has another interview.');
  expect(time.value).toBe('11:00');
  fireEvent.click(save);
  await screen.findByText('11:00');
  expect(screen.queryByRole('dialog')).toBeNull();
  expect(rescheduleInterviewApi).toHaveBeenLastCalledWith(4, 21, {
    trainer_id: '7', time: '2026-12-02 11:00', duration_minutes: 60, location: 'HQ', schedule_version: 0,
  }, 'en');
});

it('splits the appointment date and time and asks for confirmation before cancelling', async () => {
  const row = {
    id: 4, name: context.applicant_name, status: 'for interview', interview_id: 21,
    supervisor: { id: 7, name: context.interviewer_name }, time: '26-12-02 10:00',
    starts_at: '2026-12-02T10:00:00+03:00', duration_minutes: 60, schedule_version: 2, location: 'HQ',
  };
  getAllInterviewApi.mockResolvedValueOnce({ data: [row] }).mockResolvedValueOnce({ data: [] });
  cancelInterviewApi.mockResolvedValue({ message: 'Interview cancelled' });
  render(<MemoryRouter><HrInterviews /></MemoryRouter>);

  const cancel = await screen.findByRole('button', { name: 'Cancel interview for Sample Applicant' });
  expect(screen.getByRole('columnheader', { name: 'Date' })).toBeTruthy();
  expect(screen.getByRole('columnheader', { name: 'Time' })).toBeTruthy();
  expect(screen.getByRole('cell', { name: '2026-12-02' })).toBeTruthy();
  expect(screen.getByRole('cell', { name: '10:00' })).toBeTruthy();
  fireEvent.click(cancel);
  fireEvent.click(screen.getByRole('button', { name: 'Keep appointment' }));
  expect(cancelInterviewApi).not.toHaveBeenCalled();
  fireEvent.click(cancel);
  fireEvent.click(screen.getByRole('button', { name: 'Cancel interview', exact: true }));
  await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
  expect(cancelInterviewApi).toHaveBeenCalledWith(4, 21, 2, 'en');
  expect(screen.queryByRole('button', { name: 'Reschedule' })).toBeNull();
});

it.each(['en', 'ar'])('reviews a saved zero score and feedback without editing or resubmitting (%s)', async (language) => {
  await i18n.changeLanguage(language);
  getMyInterview.mockResolvedValue({ data: [{
    ...interview, application: { ...interview.application, status: 'accepted' },
    evaluation: 0, feedback: { ...context, interviewer_position: 'Network engineer', ...feedback },
  }] });
  render(<MemoryRouter><SupervisorInterviews /></MemoryRouter>);
  fireEvent.click(await screen.findByRole('button', { name: i18n.t('interviewEvaluation:view') }));
  const dialog = within(screen.getByRole('dialog'));
  for (const value of ['0', feedback.strengths, feedback.weaknesses, feedback.reason, feedback.hosting_entities[0]]) {
    expect(dialog.getByText(value)).toBeTruthy();
  }
  expect(dialog.queryByRole('textbox')).toBeNull();
  expect(dialog.getAllByRole('button')).toHaveLength(1);
  fireEvent.click(dialog.getByRole('button'));
  expect(screen.queryByRole('dialog')).toBeNull();
  expect(getInterviewFeedback).not.toHaveBeenCalled();
  expect(SetInterviewResult).not.toHaveBeenCalled();
});

it('shows legacy notes only for saved scores and preserves the unevaluated fallback', async () => {
  const completed = { ...interview, application: { ...interview.application, status: 'interviewed' } };
  getMyInterview.mockResolvedValue({ data: [
    { ...completed, evaluation: '80.50', interview_note: 'Original notes' },
    { ...completed, id: 22, evaluation: null },
  ] });
  render(<MemoryRouter><SupervisorInterviews /></MemoryRouter>);
  fireEvent.click(await screen.findByRole('button', { name: 'View evaluation' }));
  expect(screen.getByText('interviewed')).toBeTruthy();
  expect(screen.getByText('80.50')).toBeTruthy();
  expect(screen.getByText('Original notes')).toBeTruthy();
});
