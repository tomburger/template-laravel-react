import React, { useEffect, useMemo, useState } from 'react';
import { Unit } from '../services/apiHelpers';

type ViewerUnit = Pick<Unit, 'id' | 'code' | 'category'> & { tooltip?: string };
export type UnitAvailability = 'not_enrolled' | 'occupied' | 'available' | 'current' | 'swap_proposer' | 'swap_recipient';
type SelectableUnit = ViewerUnit & { availability: UnitAvailability; selectable?: boolean };

interface Props {
  imageUrl: string;
  svg: string;
  units?: ViewerUnit[];
  availability?: SelectableUnit[];
  onUnitClick?: (id: number) => void;
  onImageSize?: (size: { width: number; height: number }) => void;
  selection?: {
    units: SelectableUnit[];
    selectedId: number | null;
    onSelect: (id: number) => void;
  };
  onImageError?: () => void;
  onInvalidSvg?: () => void;
}

// Default look for shapes. Applied as inherited attributes on a wrapping <g>, so any
// fill/stroke set on a shape or its own group still wins
const DEFAULT_STYLE = { fill: 'red', 'fill-opacity': '0.3', stroke: 'red', 'stroke-width': '2' };

const UNIT_ID = /^unit-(\d+)$/;

// Parses the user's SVG and returns safe markup for inline rendering, or null if it is invalid.
// Inline rendering is needed for hover; it means scripts, handlers, <style> (which would leak
// into the page) and external references have to be removed.
const sanitizeSvg = (source: string, size: { width: number; height: number } | null, selection?: Props['selection'], availability?: Props['availability'], clickable?: boolean): string | null => {
  if (source.trim() === '') return null;
  const doc = new DOMParser().parseFromString(source, 'image/svg+xml');
  const root = doc.documentElement;
  if (root.nodeName !== 'svg' || doc.querySelector('parsererror')) return null;

  root.querySelectorAll('script, foreignObject, style, iframe, object, embed').forEach((node) => node.remove());
  [root, ...Array.from(root.querySelectorAll('*'))].forEach((node) => {
    Array.from(node.attributes).forEach((attr) => {
      const name = attr.name.toLowerCase();
      const value = attr.value.trim().toLowerCase();
      const isLink = name === 'href' || name.endsWith(':href');
      if (
        name.startsWith('on') ||
        (isLink && !value.startsWith('#')) ||
        (name === 'style' && value.includes('url('))
      ) {
        node.removeAttribute(attr.name);
      }
    });
  });

  if (!root.hasAttribute('viewBox') && size) root.setAttribute('viewBox', `0 0 ${size.width} ${size.height}`);
  root.setAttribute('width', '100%');
  root.setAttribute('height', '100%');

  const coloredUnits = selection?.units ?? availability;
  if (coloredUnits) {
    const colors: Record<UnitAvailability, string> = {
      not_enrolled: '#6c757d', occupied: '#dc3545', available: '#198754', current: '#6f42c1',
      swap_proposer: '#0d6efd', swap_recipient: '#fd7e14',
    };
    root.querySelectorAll('[id^="unit-"]').forEach((node) => {
      const match = node.id.match(UNIT_ID);
      const unit = match ? coloredUnits.find((item) => item.id === Number(match[1])) : undefined;
      if (!unit) return;
      const color = selection?.selectedId === unit.id ? '#0d6efd' : colors[unit.availability];
      [node, ...Array.from(node.querySelectorAll('path, polygon, polyline, rect, circle, ellipse, line'))].forEach((shape) => {
        shape.setAttribute('style', `fill:${color};fill-opacity:0.5;stroke:${color};stroke-width:3`);
      });
      if (selection && (unit.selectable ?? unit.availability === 'available')) node.setAttribute('cursor', 'pointer');
      if (clickable && unit.availability !== 'not_enrolled') {
        node.setAttribute('cursor', 'pointer');
        node.setAttribute('tabindex', '0');
        node.setAttribute('role', 'button');
        node.setAttribute('aria-label', [unit.code, unit.category, unit.tooltip].filter(Boolean).join(' · '));
      }
    });
  }

  const group = doc.createElementNS('http://www.w3.org/2000/svg', 'g');
  Object.entries(DEFAULT_STYLE).forEach(([name, value]) => group.setAttribute(name, value));
  while (root.firstChild) group.appendChild(root.firstChild);
  root.appendChild(group);

  return new XMLSerializer().serializeToString(root);
};

// Shows an image with an SVG laid over it; the box takes the image's aspect ratio.
// Hovering an element with id "unit-<unitId>" shows that unit's code and category.
const LocationLayoutViewer: React.FC<Props> = ({ imageUrl, svg, units = [], availability, onUnitClick, onImageSize, selection, onImageError, onInvalidSvg }) => {
  const [size, setSize] = useState<{ width: number; height: number } | null>(null);
  const [hover, setHover] = useState<{ unit: ViewerUnit; x: number; y: number; width: number; height: number } | null>(null);

  const handleLoad = (e: React.SyntheticEvent<HTMLImageElement>) => {
    const next = { width: e.currentTarget.naturalWidth, height: e.currentTarget.naturalHeight };
    setSize(next);
    onImageSize?.(next);
  };

  const markup = useMemo(() => sanitizeSvg(svg, size, selection, availability, Boolean(onUnitClick)), [svg, size, selection, availability, onUnitClick]);

  useEffect(() => {
    if (!markup) onInvalidSvg?.();
  }, [markup, onInvalidSvg]);

  const handleMouseMove = (e: React.MouseEvent<HTMLDivElement>) => {
    const match = (e.target as Element).closest?.('[id^="unit-"]')?.id.match(UNIT_ID);
    const unit = match ? units.find((item) => item.id === Number(match[1])) : undefined;
    if (!unit) {
      setHover(null);
      return;
    }
    const box = e.currentTarget.getBoundingClientRect();
    setHover({ unit, x: e.clientX - box.left, y: e.clientY - box.top, width: box.width, height: box.height });
  };

  const activateUnit = (target: EventTarget) => {
    const match = (target as Element).closest?.('[id^="unit-"]')?.id.match(UNIT_ID);
    if (!match) return;
    const id = Number(match[1]);
    if (selection?.units.some((unit) => unit.id === id && (unit.selectable ?? unit.availability === 'available'))) {
      selection.onSelect(id);
    } else if (onUnitClick && availability?.some((unit) => unit.id === id && unit.availability !== 'not_enrolled')) {
      onUnitClick(id);
    }
  };

  return (
    <div
      className="position-relative border rounded overflow-hidden"
      style={{ aspectRatio: size ? `${size.width} / ${size.height}` : undefined }}
      onMouseMove={handleMouseMove}
      onMouseLeave={() => setHover(null)}
      onClick={(event) => activateUnit(event.target)}
      onKeyDown={(event) => {
        if (onUnitClick && (event.key === 'Enter' || event.key === ' ')) {
          event.preventDefault();
          activateUnit(event.target);
        }
      }}
    >
      <img src={imageUrl} alt="" onLoad={handleLoad} onError={onImageError} className="w-100 h-100 d-block" />
      {markup && (
        <div className="position-absolute top-0 start-0 w-100 h-100" dangerouslySetInnerHTML={{ __html: markup }} />
      )}
      {hover && (
        <div
          className="position-absolute bg-dark text-white small rounded px-2 py-1 shadow"
          style={{ ...(hover.x > hover.width / 2 ? { right: hover.width - hover.x + 12 } : { left: hover.x + 12 }), ...(hover.y > hover.height / 2 ? { bottom: hover.height - hover.y + 12 } : { top: hover.y + 12 }), maxWidth: Math.max(1, Math.min(hover.width * 0.8, (hover.x > hover.width / 2 ? hover.x : hover.width - hover.x) - 16)), pointerEvents: 'none', whiteSpace: 'pre-line', zIndex: 1 }}
        >
          <strong>{hover.unit.code}</strong>
          {hover.unit.category && <span> · {hover.unit.category}</span>}
          {hover.unit.tooltip && <div>{hover.unit.tooltip}</div>}
        </div>
      )}
    </div>
  );
};

export default LocationLayoutViewer;
