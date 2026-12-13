import React from 'react';
import { useTranslation } from 'react-i18next';
import type { PaymentSettlement } from '../services/apiHelpers';

const PaymentAllocations: React.FC<{ settlements: PaymentSettlement[] }> = ({ settlements }) => {
  const { t } = useTranslation();

  if (settlements.length === 0) return <span className="text-muted">{t('adminPayments.unlinked')}</span>;

  return (
    <ul className="list-unstyled mb-0">
      {settlements.map((settlement) => (
        <li key={settlement.allocation_id}>
          <strong>{settlement.first_name} {settlement.last_name}</strong>
          <div>{settlement.season_name} · {settlement.location_name} · {settlement.unit_code}</div>
          <div>{t(`adminSeasonDetail.statuses.${settlement.status}`)} · {t('adminPayments.appliedAmount', { amount: settlement.amount })}</div>
        </li>
      ))}
    </ul>
  );
};

export default PaymentAllocations;
