import PaginatedTable from "../../../../components/ui/PaginatedTable";
import styles from "./MatchingPlacements.module.css";

export default function PositionTable({ columns, ...props }) {
  // Keep the shared table and its column headers. Repeat labels when cells stack on mobile.
  const labeled = columns.map((column) => ["title", "actions"].includes(column.key) ? column : {
    ...column,
    render: (row) => <>
      <span aria-hidden="true" className={styles.mobileLabel}>{column.header}</span>
      {column.render(row)}
    </>,
  });

  return <div className={styles.positionTable}><PaginatedTable columns={labeled} {...props} /></div>;
}
