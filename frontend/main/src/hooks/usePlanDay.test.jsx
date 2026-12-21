import { act, cleanup, renderHook } from "@testing-library/react";
import { afterEach, expect, it, vi } from "vitest";
import { getTrainingProgram } from "../Api/Trainee/trainingProgramApi";
import TrainingProgramHooks from "./TraineeHooks/trainingProgramHooks";

vi.mock("../Api/Trainee/trainingProgramApi", () => ({ getTrainingProgram: vi.fn() }));

afterEach(() => {
  cleanup();
  vi.useRealTimers();
});

it("refreshes the single trainee plan at Damascus midnight and on tab return", async () => {
  vi.useFakeTimers();
  vi.setSystemTime(new Date("2030-01-01T20:59:59Z"));
  getTrainingProgram.mockResolvedValueOnce({ data: { id: 1 } })
    .mockResolvedValueOnce({ data: { id: 2 } })
    .mockRejectedValueOnce({ response: { status: 404 } })
    .mockResolvedValueOnce({ data: { id: 3 } });
  const { result } = renderHook(TrainingProgramHooks);
  await act(() => vi.advanceTimersByTimeAsync(999));
  expect(result.current.trainingProgram.id).toBe(1);
  await act(() => vi.advanceTimersByTimeAsync(1));
  expect(result.current.trainingProgram.id).toBe(2);
  vi.setSystemTime(new Date("2030-01-05T05:00:00Z"));
  await act(async () => { document.dispatchEvent(new Event("visibilitychange")); });
  expect(result.current.notFoundMessage).toBe("not_found");
  await act(async () => { document.dispatchEvent(new Event("visibilitychange")); });
  expect(result.current.trainingProgram.id).toBe(3);
  expect(result.current.notFoundMessage).toBe("");
});
