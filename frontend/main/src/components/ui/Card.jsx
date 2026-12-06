import styles from "./Card.module.css";

export default function Card({
  as: Tag = "section",
  padded = true,
  interactive = false,
  className = "",
  children,
  ...rest
}) {
  const classes = [styles.card, padded && styles.padded, interactive && styles.interactive, className]
    .filter(Boolean)
    .join(" ");
  return <Tag className={classes} {...rest}>{children}</Tag>;
}

export function CardHeader({ icon, title, titleAs: Title = "h3", children, actions }) {
  return (
    <header className={styles.header}>
      {icon}
      <div className={styles.heading}>
        <Title className={styles.title}>{title}</Title>
        {children}
      </div>
      {actions}
    </header>
  );
}

export function CardBody({ children }) {
  return <div className={styles.body}>{children}</div>;
}

export function CardFooter({ children }) {
  return <footer className={styles.footer}>{children}</footer>;
}

export function CardIcon({ icon: Icon, tone = "brand", size = 40 }) {
  return <span className={styles.icon} data-tone={tone} style={{ "--card-icon-size": `${size}px` }}>
    <Icon size={22} aria-hidden="true" />
  </span>;
}
