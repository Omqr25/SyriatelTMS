import { Megaphone } from "lucide-react";
import Badge from "../../components/ui/Badge";
import Card, { CardBody, CardFooter, CardHeader, CardIcon } from "../../components/ui/Card";
import cardStyles from "../../components/ui/Card.module.css";
import styles from "./AnnouncementCard.module.css";

export function AnnouncementGrid({ as: Tag = "div", ...props }) {
  return <Tag className={`${cardStyles.grid} ${cardStyles.twoColumns} ${styles.grid}`} {...props} />;
}

export default function AnnouncementCard({ title, description, descriptionClassName = "", audience, dates, actions }) {
  return <Card as="article">
    <CardHeader icon={<CardIcon icon={Megaphone} />} title={title}>
      <div className={styles.metadata}>
        {dates}
        {audience && <Badge>{audience}</Badge>}
      </div>
    </CardHeader>
    <CardBody><p className={`${styles.description} ${descriptionClassName}`}>{description}</p></CardBody>
    {actions && <CardFooter>{actions}</CardFooter>}
  </Card>;
}
