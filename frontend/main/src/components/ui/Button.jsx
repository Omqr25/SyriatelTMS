import { forwardRef } from "react";
import { Loader2 } from "lucide-react";
import styles from "./Button.module.css";

const Button = forwardRef(function Button(
  {
    variant = "primary",
    size = "md",
    loading = false,
    fullWidth = false,
    icon: Icon,
    type = "button",
    className = "",
    disabled,
    disabledReason,
    children,
    ...rest
  },
  ref,
) {
  const classes = [
    styles.btn,
    styles[variant],
    styles[size],
    fullWidth && styles.block,
    className,
  ]
    .filter(Boolean)
    .join(" ");
  return (
    <button
      ref={ref}
      type={type}
      className={classes}
      disabled={disabled || loading}
      title={disabled ? disabledReason : undefined}
      {...rest}
      aria-busy={loading || rest["aria-busy"]}
    >

      {loading && (Icon || !children) ? (
        <Loader2 size={16} className={styles.spin} aria-hidden="true" />
      ) : Icon ? (
        <Icon size={16} aria-hidden="true" />
      ) : null}

      {children && (loading && !Icon ? (
        <span className={styles.loadingLabel}>
          <span>{children}</span>
          <Loader2 size={16} className={styles.spin} aria-hidden="true" />
        </span>
      ) : <span>{children}</span>)}
    </button>
  );
});

export default Button;
