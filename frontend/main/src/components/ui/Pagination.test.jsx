import { afterEach, expect, it, vi } from "vitest";
import { cleanup, fireEvent, render, screen } from "@testing-library/react";
import i18n from "../../i18n";
import Pagination from "./Pagination";
import useCardPage from "../../hooks/useCardPage";

afterEach(cleanup);

it("labels the current page, hides decorative gaps and respects loading", async () => {
  await i18n.changeLanguage("en");
  const onPageChange = vi.fn();
  const props = { currentPage: 6, totalPages: 12, onPageChange };
  const { rerender } = render(<Pagination {...props} disabled />);
  expect(screen.getByRole("navigation", { name: "Pagination" })).toBeTruthy();
  expect(screen.getByRole("button", { current: "page" }).getAttribute("aria-description")).toBe("Page 6 of 12");
  expect(screen.getAllByText("•••").every(el => el.getAttribute("aria-hidden") === "true")).toBe(true);
  fireEvent.click(screen.getByRole("button", { name: "Next page" }));
  expect(onPageChange).not.toHaveBeenCalled();
  rerender(<Pagination {...props} />);
  fireEvent.click(screen.getByRole("button", { name: "Next page" }));
  expect(onPageChange).toHaveBeenCalledWith(7);
});

function List({ items }) {
  const cards = useCardPage(items, 2);
  return <><p>{cards.items.join(",")}</p><Pagination {...cards.pagination} /></>;
}

it("returns to the last available page after deletion and hides a single page", () => {
  const { rerender } = render(<List items={[1, 2, 3, 4, 5]} />);
  fireEvent.click(screen.getByRole("button", { name: "3" }));
  expect(screen.getByText("5")).toBeTruthy();
  rerender(<List items={[1, 2, 3, 4]} />);
  expect(screen.getByText("3,4")).toBeTruthy();
  rerender(<List items={[1, 2]} />);
  expect(screen.queryByRole("navigation")).toBeNull();
});
