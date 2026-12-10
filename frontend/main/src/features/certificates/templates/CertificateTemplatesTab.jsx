import { useEffect, useLayoutEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Archive, Copy, Eye, Plus, SquarePen } from 'lucide-react';
import layout from "../../../components/layout/PageLayout.module.css";
import FloatingActionButton from "../../../components/ui/FloatingActionButton";
import Button from '../../../components/ui/Button';
import Card from '../../../components/ui/Card';
import ProgramActions from '../../../roles/hr/components/ProgramActions';
import TemplateThumbnail from './TemplateThumbnail';
import GuardedFormModal from '../../../components/ui/GuardedFormModal';
import Loading from '../../../components/ui/Loading';
import SearchFilterBar from '../../../components/ui/SearchFilterBar';
import { Field, Input } from '../../../components/ui/Field';
import { archiveCertificateTemplate, duplicateCertificateTemplate, getCertificateTemplate, listCertificateTemplates } from '../../../Api/certificateApi';
import TemplateEditor from './TemplateEditor';
import { templateError } from './templateError';
import styles from './Templates.module.css';

export default function CertificateTemplatesTab({ guard }) {
  const { t } = useTranslation('certificates', { keyPrefix: 'templates' });
  const [search, setSearch] = useState('');
  const [query, setQuery] = useState('');
  const [archived, setArchived] = useState(false);
  const [page, setPage] = useState(1);
  const [result, setResult] = useState(null);
  const [revision, setRevision] = useState(0);
  const [editor, setEditor] = useState(null);
  const pageContent = useRef(null);
  const thumbnails = useRef(new Map());
  const [dialog, setDialog] = useState(null);
  const [loading, setLoading] = useState(true);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const reload = () => setRevision(value => value + 1);

  useEffect(() => {
    if (editor || search === query) return;
    const timer = setTimeout(() => setQuery(search), 300);
    return () => clearTimeout(timer);
  }, [editor, search, query]);

  useEffect(() => {
    if (editor || search !== query) return;
    const controller = new AbortController();
    setLoading(true);
    listCertificateTemplates({ search: query.trim(), archived: archived ? 1 : 0, page }, controller.signal)
      .then(data => { if (!controller.signal.aborted) setResult(data); })
      .catch(async err => {
        if (controller.signal.aborted) return;
        const message = await templateError(err, t('requestFailed'));
        if (!controller.signal.aborted) setError(message);
      })
      .finally(() => { if (!controller.signal.aborted) setLoading(false); });
    return () => controller.abort();
  }, [search, query, archived, page, revision, editor, t]);

  function changeSearch(value) {
    setSearch(value); setPage(1); setError('');
    if (!value) setQuery('');
  }

  function changeArchived(value) {
    setArchived(value); setQuery(search); setPage(1); setError('');
  }

  useLayoutEffect(() => {
    const frame = pageContent.current?.closest("[data-page-scroll-frame]");
    if (frame) frame.scrollTop = 0;
  }, [editor]);

  async function perform(callback) {
    setBusy(true); setError('');
    try { await callback(); }
    catch (err) { setError(await templateError(err, t('requestFailed'))); }
    finally { setBusy(false); }
  }

  function open(item, mode) {
    perform(async () => setEditor({ mode, template: await getCertificateTemplate(item.id) }));
  }

  if (editor) return <div ref={pageContent} data-page-scroll="">
    <TemplateEditor key={editor.template?.id ?? 'new'} {...editor} guard={guard}
      onClose={() => { setEditor(null); setPage(1); }} onSaved={reload} />
  </div>;

  return <div ref={pageContent} className={layout.stack} data-page-scroll="">
    <FloatingActionButton icon={Plus} onClick={() => setEditor({ mode: 'create', template: null })}>{t('create')}</FloatingActionButton>
    <SearchFilterBar search={{ label: t('search'), value: search, maxLength: 255, onChange: changeSearch }}
      activeFilters={archived ? [{ key: 'archived', label: t('showArchived'), onRemove: () => changeArchived(false) }] : []}>
      <label className={styles.check}><input type="checkbox" checked={archived}
        onChange={event => changeArchived(event.target.checked)} />{t('showArchived')}</label>
    </SearchFilterBar>
    {error && <div className={styles.actions} role="alert"><span>{error}</span>
      <Button size="sm" variant="soft" onClick={() => { setError(''); reload(); }}>{t('retry')}</Button></div>}
    {loading && !result ? <Loading /> : <div className={styles.cards} aria-busy={loading}>
      {(result?.data ?? []).map(item => <Card as="article" key={item.id} className={styles.card}>
        <TemplateThumbnail key={item.version_id} item={item} cache={thumbnails.current} disabled={busy}
          onClick={() => open(item, 'preview')} t={t} />
        <div className={styles.cardHeading}>
          <h3><bdi>{item.name}</bdi></h3>
          <span className={styles.muted}>{t('version', { number: item.version })}</span>
          <ProgramActions label={t('cardActions', { name: item.name })} disabled={busy} actions={[
            { label: t('preview'), icon: Eye, run: () => open(item, 'preview') },
            ...(!item.archived ? [{ label: t('edit'), icon: SquarePen, run: () => open(item, 'edit') }] : []),
            { label: t('duplicate'), icon: Copy, run: () => {
              const initialName = `${item.name} — ${t('copy')}`;
              setDialog({ type: 'duplicate', item, name: initialName, initialName });
            } },
            ...(!item.archived ? [{ label: t('archive'), icon: Archive, destructive: true,
              run: () => setDialog({ type: 'archive', item }) }] : []),
          ]} />
        </div>
      </Card>)}
      {!result?.data?.length && <p className={styles.muted}>{t('empty')}</p>}
    </div>}
    {result?.last_page > 1 && <div className={styles.actions}>
      <Button size="sm" variant="soft" disabled={page <= 1 || loading} onClick={() => setPage(page - 1)}>{t('previous')}</Button>
      <span>{page} / {result.last_page}</span>
      <Button size="sm" variant="soft" disabled={page >= result.last_page || loading} onClick={() => setPage(page + 1)}>{t('next')}</Button>
    </div>}
    {dialog && (
      <GuardedFormModal
        title={t(dialog.type)}
        isDirty={dialog.type === 'duplicate' && dialog.name !== dialog.initialName}
        isSubmitting={busy}
        onClose={() => setDialog(null)}
      >
        {({ forceClose }) => (
          <form className={styles.stack} onSubmit={event => {
            event.preventDefault();
            perform(async () => {
              if (dialog.type === 'duplicate') await duplicateCertificateTemplate(dialog.item.id, dialog.name);
              else await archiveCertificateTemplate(dialog.item.id);
              forceClose(); setPage(1); reload();
            });
          }}>
            {dialog.type === 'duplicate'
              ? <Field label={t('name')}><Input maxLength={255} required value={dialog.name}
                onChange={event => setDialog({ ...dialog, name: event.target.value })} /></Field>
              : <p>{t('archiveConfirm', { name: dialog.item.name })}</p>}
            {error && <p role="alert" className={styles.warning}>{error}</p>}
            <Button type="submit" loading={busy}>{t(dialog.type)}</Button>
          </form>
        )}
      </GuardedFormModal>
    )}
  </div>;
}
