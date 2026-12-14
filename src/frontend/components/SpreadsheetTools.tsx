import React, { useState } from 'react';
import { createPortal } from 'react-dom';
import axios from 'axios';
import { useTranslation } from 'react-i18next';
import RightDrawer from './RightDrawer';
import { apiErrorMessage, authRequestOptions } from '../services/apiHelpers';
import './SpreadsheetTools.css';

type PreviewRow = { row: number; identifier: string; action: 'create' | 'update' | 'link' | 'invalid'; errors: string[]; values: Record<string, string>; before: Record<string, string | null> | null };
type Preview = { rows: PreviewRow[]; unchanged: number; signature: string };
type ImportResult = { created: number; updated: number; linked: number; invalid: number; unchanged: number; email_failures: { email: string; type: string }[] };

type Props = {
  baseUrl: string;
  title: string;
  columns: string[];
  rows: string[][];
  memberIds?: number[];
  canImport: boolean;
  loading: boolean;
  onImported: () => Promise<void>;
};

const SpreadsheetTools: React.FC<Props> = ({ baseUrl, title, columns, rows, memberIds, canImport, loading, onImported }) => {
  const { t } = useTranslation();
  const [file, setFile] = useState<File | null>(null);
  const [preview, setPreview] = useState<Preview | null>(null);
  const [result, setResult] = useState<ImportResult | null>(null);
  const [open, setOpen] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const download = async (template: boolean) => {
    try {
      setError(null);
      const options = { ...authRequestOptions(), responseType: 'blob' as const };
      const response = template || !memberIds
        ? await axios.get(`${baseUrl}/${template ? 'template' : 'export'}`, options)
        : await axios.post(`${baseUrl}/export`, { ids: memberIds }, options);
      const url = URL.createObjectURL(response.data);
      const link = document.createElement('a');
      link.href = url;
      link.download = `${memberIds ? 'members' : 'units'}${template ? '-template' : ''}.xlsx`;
      link.click();
      URL.revokeObjectURL(url);
    } catch (err) {
      if (axios.isAxiosError(err) && err.response?.data instanceof Blob) {
        try {
          const data: unknown = JSON.parse(await err.response.data.text());
          if (typeof data === 'object' && data !== null && 'message' in data && typeof data.message === 'string') {
            setError(data.message);
            return;
          }
        } catch (parseError) {
          console.error('Could not read the spreadsheet download error', parseError);
        }
      }
      setError(apiErrorMessage(err, t('spreadsheet.failed')));
    }
  };

  const previewFile = async () => {
    if (!file) return;
    setBusy(true);
    setError(null);
    setPreview(null);
    setResult(null);
    try {
      const form = new FormData();
      form.append('file', file);
      const response = await axios.post<Preview>(`${baseUrl}/preview`, form, authRequestOptions());
      setPreview(response.data);
    } catch (err) {
      setError(apiErrorMessage(err, t('spreadsheet.failed')));
    } finally {
      setBusy(false);
    }
  };

  const apply = async () => {
    if (!file || !preview) return;
    setBusy(true);
    setError(null);
    try {
      const form = new FormData();
      form.append('file', file);
      form.append('signature', preview.signature);
      const response = await axios.post<ImportResult>(`${baseUrl}/import`, form, authRequestOptions());
      setPreview(null);
      setResult(response.data);
      await onImported();
    } catch (err) {
      setPreview(null);
      setError(apiErrorMessage(err, t('spreadsheet.failed')));
    } finally {
      setBusy(false);
    }
  };

  return (
    <>
      <div className="d-flex flex-wrap gap-2 mb-3">
        <button type="button" className="btn btn-sm btn-outline-secondary" onClick={() => download(false)} disabled={loading}>{t('spreadsheet.export')}</button>
        <button type="button" className="btn btn-sm btn-outline-secondary" onClick={() => window.print()} disabled={loading}>{t('spreadsheet.print')}</button>
        {canImport && <button type="button" className="btn btn-sm btn-outline-secondary" onClick={() => { setOpen(true); setError(null); }}>{t('spreadsheet.import')}</button>}
      </div>
      {!open && error && <div className="alert alert-danger" role="alert">{error}</div>}
      {createPortal(<div className="spreadsheet-print">
        <h1>{title}</h1>
        <table>
          <thead><tr>{columns.map((column, index) => <th key={index}>{column}</th>)}</tr></thead>
          <tbody>{rows.map((row, index) => <tr key={index}>{row.map((cell, cellIndex) => <td key={cellIndex}>{cell}</td>)}</tr>)}</tbody>
        </table>
      </div>, document.body)}
      <RightDrawer isOpen={open} onClose={() => setOpen(false)} title={t('spreadsheet.import')} closeText={t('adminUsers.close')} disableClose={busy}>
        {error && <div className="alert alert-danger" role="alert">{error}</div>}
        {result && <div className={result.email_failures.length ? 'alert alert-warning' : 'alert alert-success'} role="status">
          <div>{t('spreadsheet.result', result)}</div>
          {result.email_failures.length > 0 && <>
            <p>{t('spreadsheet.emailFailed')}</p>
            <ul>{result.email_failures.map((failure, index) => <li key={index}>{failure.email}: {t(`spreadsheet.${failure.type}`)}</li>)}</ul>
            <a href="/resend-verification">{t('spreadsheet.verification')}</a>{' · '}
            <a href="/forgot-password">{t('spreadsheet.password')}</a>
          </>}
        </div>}
        <p>{t('spreadsheet.instructions')}</p>
        <button type="button" className="btn btn-sm btn-outline-secondary mb-3" onClick={() => download(true)} disabled={busy}>{t('spreadsheet.template')}</button>
        <label htmlFor="spreadsheet-file" className="form-label d-block">{t('spreadsheet.file')}</label>
        <input id="spreadsheet-file" className="form-control mb-3" type="file" accept=".xlsx" disabled={busy} onChange={(event) => {
          setFile(event.target.files?.[0] ?? null); setPreview(null); setResult(null); setError(null);
        }} />
        <button type="button" className="btn btn-dark btn-sm" onClick={previewFile} disabled={!file || busy}>{t('spreadsheet.preview')}</button>
        {preview && <>
          <p className="mt-3">{t('spreadsheet.previewHint')}{memberIds && ` ${t('spreadsheet.memberInvitationHint')}`}</p>
          {preview.unchanged > 0 && <p>{t('spreadsheet.unchanged', { count: preview.unchanged })}</p>}
          {preview.rows.length === 0 && <p role="status">{t('spreadsheet.noChanges')}</p>}
          {preview.rows.length > 0 && <>
          <div className="table-responsive">
            <table className="table table-sm">
              <thead><tr><th>{t('spreadsheet.row')}</th><th>{memberIds ? t('common.email') : t('adminUnits.code')}</th><th>{t('spreadsheet.action')}</th></tr></thead>
              <tbody>{preview.rows.map((row) => <tr key={row.row}>
                <td>{row.row}</td><td>{row.identifier}</td><td>
                  {t(`spreadsheet.${row.action}`)}
                  {Object.entries(row.values).filter(([field]) => field !== 'email' && field !== 'code').map(([field, value]) => <div className="small" key={field}>
                    {t(`spreadsheet.fields.${field}`)}: {row.before && field in row.before ? `${row.before[field] || '—'} → ` : ''}{value || '—'}
                  </div>)}
                  {row.errors.map((message, index) => <div className="text-danger" key={index}>{message}</div>)}
                </td>
              </tr>)}</tbody>
            </table>
          </div>
          <button type="button" className="btn btn-dark" onClick={apply} disabled={busy || !preview.rows.some((row) => row.action !== 'invalid')}>{t('spreadsheet.apply')}</button>
          </>}
        </>}
      </RightDrawer>
    </>
  );
};

export default SpreadsheetTools;
