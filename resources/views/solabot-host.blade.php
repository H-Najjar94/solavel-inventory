<script nonce="{{ $cspNonce ?? '' }}">
(() => {
    if (customElements.get('solavel-bot')) return;
    class SolavelBot extends HTMLElement {
        connectedCallback() {
            if (!this.shadowRoot) {
                const labels = {
                    en: 'Open SolaBot', ar: 'فتح SolaBot', de: 'SolaBot öffnen', es: 'Abrir SolaBot',
                    fr: 'Ouvrir SolaBot', it: 'Apri SolaBot', pt: 'Abrir SolaBot', ru: 'Открыть SolaBot',
                    tr: 'SolaBot’u aç', ur: 'SolaBot کھولیں', zh: '打开 SolaBot'
                };
                const label = labels[document.documentElement.lang.split('-')[0]] || labels.en;
                const product = 'SolaBot';
                this.attachShadow({mode:'open'}).innerHTML = `
                    <style>
                        :host { position:fixed;inset-inline-end:18px;bottom:calc(18px + env(safe-area-inset-bottom));z-index:1040 }
                        button { display:flex;align-items:center;justify-content:center;gap:8px;background:#183c84;color:white;cursor:pointer;
                            font:600 15px system-ui;border:1px solid #ffffff50;border-radius:26px;padding:0 17px;height:48px;box-shadow:0 5px 20px #132e5840 }
                        button:hover { background:#2352af }
                        button:focus-visible { outline:3px solid #4ea8ff;outline-offset:3px }
                        dialog { position:fixed;inset:auto 0 0 auto;margin:18px;width:min(510px,calc(100vw - 36px));height:min(780px,calc(100dvh - 36px));
                            max-width:none;max-height:none;overflow:hidden;border:0;border-radius:20px;padding:0;box-shadow:0 10px 50px #12203e45 }
                        :host(:dir(rtl)) dialog { inset:auto auto 0 0 }
                        dialog::backdrop { background:#14213b38 }
                        iframe { display:block;width:100%;height:100%;border:0 }
                        @media(max-width:720px) {
                            :host { bottom:calc(80px + env(safe-area-inset-bottom));inset-inline-end:12px }
                            button { width:48px;padding:0 } span { display:none }
                            dialog { margin:0;width:100vw;height:100dvh;border-radius:0 }
                        }
                        @media print { :host { display:none } }
                    </style>
                    <button type="button" aria-label="${label}" aria-haspopup="dialog">
                        <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                            <rect x="3" y="6" width="18" height="14" rx="6"/><path d="M12 2v4M8 11v4m8-4v4" stroke-linecap="round"/>
                        </svg><span>SolaBot</span>
                    </button>
                    <dialog aria-label="${product}"><iframe title="${product}" referrerpolicy="no-referrer"></iframe></dialog>`;
            }
            const dialog = this.shadowRoot.querySelector('dialog');
            const frame = dialog.querySelector('iframe');
            const button = this.shadowRoot.querySelector('button');
            const origin = 'https://solavel.com';
            button.onclick = () => {
                const url = new URL('/api/solabot/workspace/stock', origin);
                url.searchParams.set('lang', document.documentElement.lang.split('-')[0]);
                if (document.querySelector('html.dark,html[data-theme=dark],body.dark,body[data-theme=dark]')) url.searchParams.set('theme','dark');
                if (frame.src !== url.href) frame.src = url.href;
                dialog.showModal();
                frame.focus();
            };
            dialog.onclose = () => button.focus();
            dialog.onclick = event => { if (event.target === dialog) dialog.close(); };
            this.onMessage = async event => {
                if (event.origin !== origin || event.source !== frame.contentWindow) return;
                if (event.data === 'solabot:close') dialog.close();
                if (event.data !== 'solabot:identity') return;
                // The help window asks who is signed in. The answer is a short-lived signed note, never a password or session.
                const note = await fetch({!! json_encode(parse_url(route('solabot.identity'), PHP_URL_PATH), JSON_UNESCAPED_SLASHES) !!}, {credentials:'same-origin', cache:'no-store', headers:{Accept:'application/json'}})
                    .then(response => response.ok && !response.redirected ? response.json() : {}).catch(() => ({}));
                frame.contentWindow?.postMessage({...note, type:'solabot:identity'}, origin);
            };
            window.addEventListener('message', this.onMessage);
        }
        disconnectedCallback() { window.removeEventListener('message', this.onMessage); }
    }
    customElements.define('solavel-bot', SolavelBot);
})();
</script>
<solavel-bot></solavel-bot>
