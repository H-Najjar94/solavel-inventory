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

export function ScanAttachmentAction({ app, company, record, disabled, onFile }: Props) {
    const lang = document.documentElement.lang.split('-')[0];
    const language = Object.prototype.hasOwnProperty.call(labels, lang) ? lang : 'en';
    const copy = labels[language];
    const pending = useRef('');
    const [message, setMessage] = useState('');
    const target = useRef<HTMLButtonElement>(null);
    useEffect(() => { pending.current = ''; setMessage(''); }, [app, company, record]);
    if (!company) return null;
    function open() {
        const Ticket = crypto.randomUUID();
        const descriptor = { Ticket, App: app, Company: company, Record: record, Language: language };
        const bytes = new TextEncoder().encode(JSON.stringify(descriptor));
        const encoded = btoa(String.fromCharCode(...bytes)).replace(/=/g, '').replace(/\+/g, '-').replace(/\//g, '_');
        pending.current = 'SolaScanner-' + Ticket.replace(/-/g, '') + '.pdf';
        setMessage(copy[1]);
        target.current?.focus();
        window.location.href = 'solascanner://scan/' + encoded;
    }
    return <span>
        <button ref={target} type="button" disabled={disabled} onClick={open} onPaste={event => {
            if (!pending.current || disabled) return;
            event.preventDefault();
            const file = event.clipboardData.files[0];
            if (!file || file.name !== pending.current) { setMessage(copy[2]); return; }
            pending.current = '';
            setMessage('');
            onFile(file);
        }}>{copy[0]}</button>
        {message && <small role="status"> {message}</small>}
    </span>;
}
