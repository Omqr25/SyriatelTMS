import { useEffect, useRef, useState } from 'react';
import PrimaryTabs from "../../components/layout/PrimaryTabs";
import { useHrTabs } from '../../roles/hr/components/HrTabs';
import { useTranslation } from 'react-i18next';
import layout from "../../components/layout/PageLayout.module.css";
import Button from '../../components/ui/Button';
import PaginatedTable from '../../components/ui/PaginatedTable';
import Loading from '../../components/ui/Loading';
import { getCertificates } from '../../Api/certificateApi';
import styles from './CertificatesPage.module.css';
import CertificateArchiveTab from './CertificateArchiveTab';
import { CertificateFileProvider, CertificateFileButtons } from './CertificateFileActions';
import CertificateIssuanceTab from './CertificateIssuanceTab';
import CertificateNameForm from './CertificateNameForm';
import CertificateTemplatesTab from './templates/CertificateTemplatesTab';

export default function CertificatesPage() {
  const { t } = useTranslation('certificates');
  const [certificates, setCertificates] = useState([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const mounted = useRef(false);
  useEffect(() => { mounted.current = true; return () => { mounted.current = false; }; }, []);

  async function message(err) {
    let data = err.response?.data;
    if (data instanceof Blob) {
      try { data = JSON.parse(await data.text()); } catch { data = null; }
    }
    return data?.errors ? Object.values(data.errors).flat().join(' ') : data?.message || t('failed');
  }

  async function load() {
    setLoading(true); setError('');
    try {
      const items = await getCertificates();
      if (mounted.current) setCertificates(items);
    } catch (err) { if (mounted.current) setError(await message(err)); }
    finally { if (mounted.current) setLoading(false); }
  }
  useEffect(() => { load(); }, []);

  const columns = [
    { key: 'program_name', header: t('program') },
    { key: 'issue_date', compact: true, header: t('issuedOn') },
    { key: 'actions', align: 'center', compact: true, header: t('actions'), render: certificate => <CertificateFileButtons certificate={certificate} /> },
  ];

  return <CertificateFileProvider><section className={layout.stack} data-page-scroll="">
    <p className={styles.description}>{t('description')}</p>
    <CertificateNameForm />
    {loading ? <Loading /> : error ? <div role="alert">{error} <Button onClick={load}>{t('retry')}</Button></div> :
      <PaginatedTable defaultSortKey="issue_date" columns={columns} rows={certificates} emptyText={t('empty')} />}
  </section></CertificateFileProvider>;
}

export const certificateTabs = ['templates', 'issuance', 'archive'].map(id => ({ id, label: `certificates:tabs.${id}` }));

export function HrCertificatesPage() {
  const { t } = useTranslation('certificates');
  const guard = useRef(null);
  const { selected: tab, select } = useHrTabs(certificateTabs.map(tab => tab.id), () => !guard.current || guard.current());

  return <section className={layout.tabbed}>
    <PrimaryTabs label={t('title')} tabs={certificateTabs.map(({ id, label }) => ({ id, text: t(label) }))}
      prefix="certificates" panelId="certificates-panel" selected={tab} select={select} />
    <section id="certificates-panel" role="tabpanel" aria-labelledby={`certificates-tab-${tab}`}>
      {tab === 'templates' ? <CertificateTemplatesTab guard={guard} />
        : tab === 'issuance' ? <CertificateIssuanceTab /> : <CertificateArchiveTab />}
    </section>
  </section>;
}
