import React from 'react';
import Header from './Header';
import Footer from './Footer';
import HelpDrawer from './HelpDrawer';

interface PageLayoutProps {
  children: React.ReactNode;
  mainClassName?: string;
}

const PageLayout: React.FC<PageLayoutProps> = ({ children, mainClassName = 'flex-grow-1 container my-2' }) => {
  return (
    <div className="d-flex flex-column min-vh-100" style={{ backgroundColor: '#f8f9fa' }}>
      <Header />
      <div className="page-layout-content d-flex flex-grow-1">
        <HelpDrawer />
        <main className={mainClassName} style={{ flex: '1 1 0%', minWidth: 0 }}>
          {children}
        </main>
      </div>
      <Footer />
    </div>
  );
};

export default PageLayout;
