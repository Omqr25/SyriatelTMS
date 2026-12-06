import { useTranslation } from 'react-i18next';
import SemanticStatusBadge from "../../../components/ui/StatusBadge";

/** kind: applicant | interview | attendance */
export default function StatusBadge({ kind = 'applicant', status }) {
  const { t } = useTranslation();
  return <SemanticStatusBadge domain={kind} status={status}>{t(`status.${kind}.${status}`)}</SemanticStatusBadge>;
}
