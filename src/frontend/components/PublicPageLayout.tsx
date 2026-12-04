import React from 'react';
import HelpDrawer from './HelpDrawer';

const PublicPageLayout: React.FC<{ children: React.ReactNode }> = ({ children }) => (
  <div className="page-layout-content d-flex min-vh-100">
    <HelpDrawer />
    <div style={{ flex: '1 1 0%', minWidth: 0 }}>{children}</div>
  </div>
);

export default PublicPageLayout;
