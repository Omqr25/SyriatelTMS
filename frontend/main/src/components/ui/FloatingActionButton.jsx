import Button from "./Button";
import styles from "./FloatingActionButton.module.css";

export default function FloatingActionButton(props) {
  return <Button {...props} className={styles.button} data-floating-action="" />;
}
