import { cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { MemoryRouter, Route, Routes } from "react-router-dom";
import { afterEach, expect, it, vi } from "vitest";
import i18n from "../../i18n";
import { listTraineeSurveys } from "./traineeSurveyApi";
import TraineeSurveysPage from "./TraineeSurveysPage";

vi.mock("./traineeSurveyApi");
vi.mock("../../context/NotificationContext", () => ({ useNotifications: () => ({}) }));
afterEach(cleanup);

it.each(["ar", "en"])("keeps the correct survey action and complete content in %s", async (language) => {
  await i18n.changeLanguage(language);
  const description = "ملاحظات حول البرنامج • Training feedback ".repeat(10).trim();
  const cases = [["pending", "open"], ["draft", "resume"], ["submitted", "view"]];
  listTraineeSurveys.mockResolvedValue(cases.map(([status], index) => ({
    id: index + 1, title: `Survey ${index + 1}`, description, status: "open",
    participation_status: status, can_respond: status !== "submitted", closes_at: "2099-12-01T10:00:00Z",
  })));
  render(<MemoryRouter><TraineeSurveysPage /></MemoryRouter>);
  const cards = await screen.findAllByRole("article");
  expect(cards).toHaveLength(cases.length);
  cases.forEach(([, action], index) => {
    const card = within(cards[index]);
    expect(card.getByText(description)).toBeTruthy();
    expect(card.getByRole("link", { name: i18n.t(`traineeSurvey:${action}`) }).getAttribute("href"))
      .toBe(`/trainee/surveys/${index + 1}`);
  });
});

it("opens the survey with Space on its single primary link", async () => {
  await i18n.changeLanguage("en");
  listTraineeSurveys.mockResolvedValue([{ id: 8, title: "Feedback", status: "closed" }]);
  render(<MemoryRouter initialEntries={["/trainee/surveys"]}><Routes>
    <Route path="/trainee/surveys" element={<TraineeSurveysPage />} />
    <Route path="/trainee/surveys/8" element={<p>Selected survey</p>} />
  </Routes></MemoryRouter>);
  const link = await screen.findByRole("link");
  fireEvent.keyDown(link, { key: " " });
  expect(await screen.findByText("Selected survey")).toBeTruthy();
});
