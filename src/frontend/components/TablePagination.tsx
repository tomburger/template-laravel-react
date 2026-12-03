import React from 'react';
import { useTranslation } from 'react-i18next';

const PAGE_SIZES = [10, 20, 30, 40, 50, 60, 70, 80, 90, 100];

type Props = {
  id: string;
  pageSize: number;
  currentPage: number;
  totalPages: number;
  startIndex: number;
  total: number;
  pageSizeLabel: string;
  summary: string;
  navigationLabel: string;
  onPageChange: (page: number) => void;
  onPageSizeChange: (size: number) => void;
};

const TablePagination: React.FC<Props> = ({
  id, pageSize, currentPage, totalPages, startIndex, total,
  pageSizeLabel, summary, navigationLabel, onPageChange, onPageSizeChange,
}) => {
  const { t } = useTranslation();

  return (
    <div className="d-flex flex-wrap align-items-center justify-content-between gap-3 mt-3">
      <div className="d-flex align-items-center gap-2">
        <label htmlFor={`${id}-page-size`}>{pageSizeLabel}</label>
        <select
          id={`${id}-page-size`}
          className="form-select form-select-sm w-auto"
          value={pageSize}
          onChange={(event) => onPageSizeChange(Number(event.target.value))}
        >
          {PAGE_SIZES.map((size) => <option key={size} value={size}>{size}</option>)}
        </select>
      </div>
      <span aria-live="polite">
        {t(summary, {
          start: total === 0 ? 0 : startIndex + 1,
          end: Math.min(startIndex + pageSize, total),
          total,
        })}
      </span>
      <nav className="d-flex flex-wrap align-items-center gap-2" aria-label={navigationLabel}>
        <button type="button" className="btn btn-outline-secondary btn-sm" onClick={() => onPageChange(1)} disabled={currentPage === 1}>
          {t('tablePagination.firstPage')}
        </button>
        <button type="button" className="btn btn-outline-secondary btn-sm" onClick={() => onPageChange(currentPage - 1)} disabled={currentPage === 1}>
          {t('tablePagination.previousPage')}
        </button>
        <span aria-live="polite">{t('tablePagination.pageNumber', { page: currentPage, total: totalPages })}</span>
        <button type="button" className="btn btn-outline-secondary btn-sm" onClick={() => onPageChange(currentPage + 1)} disabled={currentPage === totalPages}>
          {t('tablePagination.nextPage')}
        </button>
        <button type="button" className="btn btn-outline-secondary btn-sm" onClick={() => onPageChange(totalPages)} disabled={currentPage === totalPages}>
          {t('tablePagination.lastPage')}
        </button>
      </nav>
    </div>
  );
};

export default TablePagination;
