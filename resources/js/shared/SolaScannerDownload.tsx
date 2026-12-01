import React from 'react';

const labels: Record<string, string> = {
    "ar": "تنزيل SolaScanner لنظام Windows (نسخة معاينة غير موقّعة)",
    "de": "SolaScanner für Windows herunterladen (unsignierte Vorschau)",
    "en": "Download SolaScanner for Windows (unsigned preview)",
    "es": "Descargar SolaScanner para Windows (versión preliminar sin firmar)",
    "fr": "Télécharger SolaScanner pour Windows (aperçu non signé)",
    "it": "Scarica SolaScanner per Windows (anteprima non firmata)",
    "pt": "Baixar SolaScanner para Windows (prévia sem assinatura)",
    "ru": "Скачать SolaScanner для Windows (предварительная версия без подписи)",
    "tr": "Windows için SolaScanner’ı indir (imzasız önizleme)",
    "ur": "Windows کے لیے SolaScanner ڈاؤن لوڈ کریں (غیر دستخط شدہ پیشگی نسخہ)",
    "zh": "下载适用于 Windows 的 SolaScanner（未签名预览版）"
};

export function SolaScannerDownload() {
    const language = document.documentElement.lang.toLowerCase().split('-')[0];
    return <a href="https://solavel.com/downloads/solascanner/preview" target="_blank" rel="noopener noreferrer" data-download-file>
        {labels[language] || labels.en}
    </a>;
}
