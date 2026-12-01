import './ScanAttachmentAction.css';
import scannerLogo from './SolaScanner.svg';
import React, { useEffect, useRef, useState } from 'react';

const labels: Record<string, [string, string, string]> = {
    en: ['Scan with SolaScanner', 'Return here and press Ctrl+V after sending the PDF.', 'This PDF belongs to another scan.'],
    ar: ['المسح باستخدام SolaScanner', 'بعد إرسال ملف PDF، ارجع إلى هنا واضغط Ctrl+V.', 'ملف PDF هذا يخص عملية مسح أخرى.'],
    de: ['Mit SolaScanner scannen', 'Nach dem Senden der PDF hier Strg+V drücken.', 'Diese PDF gehört zu einem anderen Scan.'],
    es: ['Escanear con SolaScanner', 'Después de enviar el PDF, vuelva aquí y pulse Ctrl+V.', 'Este PDF pertenece a otro escaneo.'],
    fr: ['Numériser avec SolaScanner', 'Après l’envoi du PDF, revenez ici et appuyez sur Ctrl+V.', 'Ce PDF appartient à une autre numérisation.'],
    it: ['Scansiona con SolaScanner', 'Dopo aver inviato il PDF, torna qui e premi Ctrl+V.', 'Questo PDF appartiene a un’altra scansione.'],
    pt: ['Digitalizar com SolaScanner', 'Após enviar o PDF, volte aqui e prima Ctrl+V.', 'Este PDF pertence a outra digitalização.'],
    ru: ['Сканировать в SolaScanner', 'После отправки PDF вернитесь сюда и нажмите Ctrl+V.', 'Этот PDF относится к другому сканированию.'],
    tr: ['SolaScanner ile tara', 'PDF’yi gönderdikten sonra buraya dönüp Ctrl+V tuşlarına basın.', 'Bu PDF başka bir taramaya ait.'],
    ur: ['SolaScanner سے اسکین کریں', 'PDF بھیجنے کے بعد یہاں واپس آ کر Ctrl+V دبائیں۔', 'یہ PDF کسی اور اسکین کی ہے۔'],
    zh: ['使用 SolaScanner 扫描', '发送 PDF 后，请返回此处并按 Ctrl+V。', '此 PDF 属于另一项扫描。'],
};

type Props = {
    app: 'SolaStaff' | 'SolaCount' | 'SolaInv' | 'SolaProj';
    company?: string | null;
    record: string;
    disabled?: boolean;
    onFile: (file: File) => void;
};

const hex = (buffer: ArrayBuffer) => Array.from(new Uint8Array(buffer), b => b.toString(16).padStart(2, '0')).join('');

async function receive(ticket: string, signal: AbortSignal): Promise<File | null> {
    const id = ticket.replace(/-/g, '');
    const key = new TextEncoder().encode(id);
    const route = hex(await crypto.subtle.digest('SHA-256', key));
    const port = 50000 + parseInt(id.slice(0, 4), 16) % 12000;
    for (let attempt = 0; attempt < 18 && !signal.aborted; attempt++) {
        let response: Response;
        try {
            response = await fetch('http://127.0.0.1:' + port + '/scan/' + route, {
                signal, credentials: 'omit', cache: 'no-store', referrerPolicy: 'no-referrer', redirect: 'error',
            });
        } catch {
            if (signal.aborted) return null;
            await new Promise(resolve => setTimeout(resolve, 1000));
            continue;
        }
        if (!response.ok || response.headers.get('Content-Type') !== 'application/pdf') return null;
        const proof = response.headers.get('X-SolaScanner-Proof') || '';
        if (!/^[0-9a-f]{64}$/.test(proof)) return null;
        const bytes = await response.arrayBuffer();
        const auth = await crypto.subtle.importKey('raw', key, { name: 'HMAC', hash: 'SHA-256' }, false, ['verify']);
        const signature = Uint8Array.from(proof.match(/../g)!, n => parseInt(n, 16));
        if (!await crypto.subtle.verify('HMAC', auth, signature, bytes)) return null;
        return new File([bytes], 'SolaScanner-' + id + '.pdf', { type: 'application/pdf' });
    }
    return null;
}

export function ScanAttachmentAction({ app, company, record, disabled, onFile }: Props) {
    const lang = document.documentElement.lang.split('-')[0];
    const language = Object.prototype.hasOwnProperty.call(labels, lang) ? lang : 'en';
    const copy = labels[language];
    const pending = useRef('');
    const [message, setMessage] = useState('');
    const target = useRef<HTMLButtonElement>(null);
    const transfer = useRef<AbortController | null>(null);
    const accept = useRef(onFile);
    accept.current = onFile;
    useEffect(() => {
        pending.current = '';
        setMessage('');
        return () => { transfer.current?.abort(); pending.current = ''; };
    }, [app, company, record, disabled]);
    if (!company) return null;
    function open() {
        transfer.current?.abort();
        const controller = new AbortController();
        transfer.current = controller;
        const Ticket = crypto.randomUUID();
        const descriptor = { Ticket, App: app, Company: company!.slice(0, 150), Record: record.slice(0, 150), Language: language, Origin: location.origin };
        const bytes = new TextEncoder().encode(JSON.stringify(descriptor));
        const encoded = btoa(String.fromCharCode(...bytes)).replace(/=/g, '').replace(/\+/g, '-').replace(/\//g, '_');
        pending.current = 'SolaScanner-' + Ticket.replace(/-/g, '') + '.pdf';
        setMessage(company + ' · ' + app + ' · ' + record);
        target.current?.focus();
        window.location.href = 'solascanner://scan/' + encoded;
        void receive(Ticket, controller.signal).catch(() => null).then(file => {
            if (controller.signal.aborted) return;
            if (!file || file.name !== pending.current) { setMessage(copy[1]); return; }
            pending.current = '';
            setMessage('');
            accept.current(file);
        });
    }
    return <span className="solascanner-attachment">
        <button ref={target} type="button" disabled={disabled} onClick={open} onPaste={event => {
            if (!pending.current || disabled) return;
            event.preventDefault();
            const file = event.clipboardData.files[0];
            if (!file || file.name !== pending.current) { setMessage(copy[2]); return; }
            pending.current = '';
            transfer.current?.abort();
            setMessage('');
            onFile(file);
        }}><img src={scannerLogo} alt="" />{copy[0]}</button>
        {message && <small role="status"> {message}</small>}
    </span>;
}
