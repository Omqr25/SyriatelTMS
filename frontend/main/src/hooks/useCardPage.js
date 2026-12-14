import { useState } from "react";

// Only slice the display collection. Selectors, totals and actions use the full data.
export const cardPageSizes = {
  hrPrograms: 6,
  departments: 12,
  archivePrograms: 12,
  announcements: 8,
  supervisorPrograms: 4,
  tasks: 9,
  traineeSurveys: 10,
};

export function cardPage(items, size, requested, onPageChange) {
  const totalPages = Math.ceil(items.length / size);
  const page = Number(requested);
  const currentPage = Number.isSafeInteger(page) && page > 0
    ? Math.min(page, totalPages || 1) : 1;
  const start = (currentPage - 1) * size;
  return {
    items: items.slice(start, start + size),
    pagination: { currentPage, totalPages, onPageChange },
  };
}

export default function useCardPage(items, size) {
  const [page, setPage] = useState(1);
  const result = cardPage(items, size, page, setPage);
  if (page !== result.pagination.currentPage) setPage(result.pagination.currentPage);
  return result;
}
