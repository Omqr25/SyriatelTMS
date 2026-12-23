import { useMemo, useState } from "react";
import { useTranslation } from "react-i18next";

export function usePageSort(setPage, defaultKey) {
  const [params, setParams] = useState({});
  return {
    params,
    sort: { key: params.sort ?? defaultKey, direction: params.direction ?? "desc" },
    onSort(sort, direction) {
      setParams({ sort, direction });
      setPage(1);
    },
  };
}

function compare(a, b, collator, direction) {
  if (a == null || a === "") return b == null || b === "" ? 0 : 1;
  if (b == null || b === "") return -1;
  const order = Number.isFinite(Number(a)) && Number.isFinite(Number(b))
    ? Number(a) - Number(b) : collator.compare(a, b);
  return direction === "asc" ? order : -order;
}

// Sort complete lists before paging. Server-paged tables supply their own order.
export function useTableSort(rows, columns, defaultKey, onChange) {
  const { i18n } = useTranslation();
  const [sort, setSort] = useState(null);
  const active = sort ?? { key: defaultKey, direction: "desc" };
  const column = columns.find(c => c.key === active.key);
  const value = column?.sortValue ?? (row => row[active.key]);
  const language = i18n?.language;
  const collator = useMemo(() => new Intl.Collator(language, { numeric: true, sensitivity: "base" }), [language]);
  const ordered = active.key ? [...rows].sort((a, b) =>
    compare(value(a), value(b), collator, active.direction)
      || compare(a.id, b.id, collator, "desc")) : rows;

  return {
    rows: ordered,
    sort: active,
    onSort(key, direction) {
      setSort({ key, direction });
      onChange?.();
    },
  };
}
