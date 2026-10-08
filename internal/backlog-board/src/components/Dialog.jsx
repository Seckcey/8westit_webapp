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
    document.body.classList.add('dialog-open');
    return () => {
      dialog.close();
      document.body.classList.remove('dialog-open');
      if (previous instanceof HTMLElement && previous.isConnected) previous.focus();
    };
  }, []);
  return <dialog ref={ref} className={wide ? 'drawer wide' : 'drawer'} aria-labelledby="dialog-title" onCancel={event => { event.preventDefault(); closeRef.current(); }}>
    <header className="drawer-top"><span id="dialog-title">{title}</span><button className="icon-button" aria-label="Close details" onClick={onClose}><Icon name="close" /></button></header>
    {children}
  </dialog>;
}
