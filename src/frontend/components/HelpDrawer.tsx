import React, { useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useLocation } from 'react-router-dom';
import { useAuth } from '../context/AuthContext';
import MarkdownViewer from './MarkdownViewer';
import { getHelpContent } from './helpContent';
import { getTerminology } from '../config';

const DEFAULT_WIDTH = 320;
const MIN_WIDTH = 240;
const MAX_WIDTH = 560;
const COLLAPSED_WIDTH = 52;
const MIN_CONTENT_WIDTH = 240;
const COLLAPSE_BREAKPOINT = 1280;

const HelpDrawer: React.FC = () => {
  const { t, i18n } = useTranslation();
  const { pathname } = useLocation();
  const { user, isAuthenticated } = useAuth();
  const language = i18n.resolvedLanguage ?? i18n.language;
  const content = getHelpContent(pathname, language, isAuthenticated ? user : null, getTerminology(language));
  const [isOpen, setIsOpen] = useState(false);
  const [width, setWidth] = useState(DEFAULT_WIDTH);
  const [isResizing, setIsResizing] = useState(false);
  const layoutRef = useRef<HTMLDivElement>(null);

  const getWidthBounds = () => {
    const layout = layoutRef.current?.parentElement;
    const availableWidth = layout?.clientWidth ?? window.innerWidth;
    const maxWidth = Math.max(
      COLLAPSED_WIDTH,
      Math.min(MAX_WIDTH, availableWidth - MIN_CONTENT_WIDTH)
    );

    return { min: Math.min(MIN_WIDTH, maxWidth), max: maxWidth };
  };

  const clampWidth = (nextWidth: number) => {
    const bounds = getWidthBounds();
    return Math.max(bounds.min, Math.min(bounds.max, nextWidth));
  };

  useEffect(() => {
    setWidth(clampWidth(DEFAULT_WIDTH));

    const handleWindowResize = () => {
      setWidth((currentWidth) => clampWidth(currentWidth));
      if (window.innerWidth < COLLAPSE_BREAKPOINT) {
        setIsOpen(false);
      }
    };
    window.addEventListener('resize', handleWindowResize);
    return () => window.removeEventListener('resize', handleWindowResize);
  }, []);

  const resizeTo = (clientX: number) => {
    const left = layoutRef.current?.parentElement?.getBoundingClientRect().left ?? 0;
    setWidth(clampWidth(clientX - left));
  };

  const handleResizeKeyDown = (event: React.KeyboardEvent<HTMLDivElement>) => {
    if (event.key === 'ArrowLeft' || event.key === 'ArrowRight') {
      event.preventDefault();
      setWidth((currentWidth) => clampWidth(currentWidth + (event.key === 'ArrowRight' ? 16 : -16)));
    } else if (event.key === 'Home') {
      event.preventDefault();
      setWidth(getWidthBounds().min);
    } else if (event.key === 'End') {
      event.preventDefault();
      setWidth(getWidthBounds().max);
    }
  };

  return (
    <div ref={layoutRef} className="help-drawer-layout">
      <aside
        className={`help-drawer${isOpen ? '' : ' help-drawer--collapsed'}${isResizing ? ' help-drawer--resizing' : ''}`}
        style={{ width: isOpen ? width : COLLAPSED_WIDTH, flexBasis: isOpen ? width : COLLAPSED_WIDTH }}
        aria-label={t('helpDrawer.panel')}
      >
        {isOpen ? (
          <>
            <section className="help-drawer__panel" aria-label={t('helpDrawer.title')}>
              <header className="help-drawer__header">
                <h2 className="help-drawer__title">{t('helpDrawer.title')}</h2>
                <button
                  type="button"
                  className="help-drawer__toggle"
                  onClick={() => setIsOpen(false)}
                  aria-label={t('helpDrawer.collapse')}
                  title={t('helpDrawer.collapse')}
                >
                  <span aria-hidden="true">&lsaquo;</span>
                </button>
              </header>
              <div className="help-drawer__body">
                <MarkdownViewer content={content} />
              </div>
            </section>
            <div
              className="help-drawer__separator"
              role="separator"
              aria-label={t('helpDrawer.resize')}
              aria-orientation="vertical"
              aria-valuemin={getWidthBounds().min}
              aria-valuemax={getWidthBounds().max}
              aria-valuenow={width}
              tabIndex={0}
              onPointerDown={(event) => {
                if (event.button !== 0) return;
                event.currentTarget.setPointerCapture(event.pointerId);
                setIsResizing(true);
              }}
              onPointerMove={(event) => {
                if (isResizing) resizeTo(event.clientX);
              }}
              onPointerUp={() => setIsResizing(false)}
              onPointerCancel={() => setIsResizing(false)}
              onKeyDown={handleResizeKeyDown}
            />
          </>
        ) : (
          <button
            type="button"
            className="help-drawer__collapsed-toggle"
            onClick={() => setIsOpen(true)}
            aria-label={t('helpDrawer.expand')}
            title={t('helpDrawer.expand')}
          >
            <span className="help-drawer__help-icon" aria-hidden="true">?</span>
          </button>
        )}
      </aside>
    </div>
  );
};

export default HelpDrawer;
