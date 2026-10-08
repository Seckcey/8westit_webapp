import React, { useEffect, useRef } from 'react';
import Icon from './Icon.jsx';

export default function Dialog({ children, title, onClose, wide = false }) {
  const ref = useRef(null);
  const closeRef = useRef(onClose);
  closeRef.current = onClose;
  useEffect(() => {
    const previous = document.activeElement;
    const dialog = ref.current;
    dialog.showModal();
    dialog.querySelector('[data-initial-focus]')?.focus();
    document.body.classList.add('dialog-open');
    return () => {
      dialog.close();
      document.body.classList.remove('dialog-open');
      if (previous instanceof HTMLElement && previous.isConnected) previous.focus();
    };
  }, []);
  function containFocus(event) {
    if (event.key !== 'Tab') return;
    const controls = [...ref.current.querySelectorAll('button:not(:disabled), a[href], input:not(:disabled), select:not(:disabled), textarea:not(:disabled), summary, [tabindex]:not([tabindex="-1"])')]
      .filter(node => node.getClientRects().length && getComputedStyle(node).visibility !== 'hidden');
    const first = controls[0], last = controls.at(-1);
    if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last?.focus(); }
    else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first?.focus(); }
  }
  return <dialog ref={ref} className={wide ? 'drawer wide' : 'drawer'} aria-labelledby="dialog-title" onKeyDown={containFocus} onCancel={event => { event.preventDefault(); closeRef.current(); }}>
    <header className="drawer-top"><span id="dialog-title">{title}</span><button className="icon-button" aria-label="Close details" onClick={onClose}><Icon name="close" /></button></header>
    {children}
  </dialog>;
}
