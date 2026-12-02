import { useCallback, useEffect, useRef, useState } from 'react';

/**
 * A mail as its sender laid it out, in a frame of its own so its styles stay
 * inside. Nothing in it runs, and nothing loads but images the mail carries
 * itself, which come from here.
 */
export function MailFrame({ html, title }: { html: string; title: string }) {
    const frame = useRef<HTMLIFrameElement>(null);
    const [height, setHeight] = useState(120);
    const observer = useRef<ResizeObserver | null>(null);

    // As tall as the mail, also once its images are there or it gets narrower.
    const fit = useCallback(() => {
        const body = frame.current?.contentDocument?.body;

        if (!body) {
            return;
        }

        observer.current?.disconnect();
        observer.current = new ResizeObserver(() =>
            setHeight(Math.ceil(body.getBoundingClientRect().height) + 2),
        );
        observer.current.observe(body);
    }, []);

    // Not after its images: those may take a while, and the text is there.
    useEffect(() => {
        const waiting = setInterval(() => {
            const inner = frame.current?.contentDocument;

            if (
                inner?.URL === 'about:srcdoc' &&
                inner.readyState !== 'loading'
            ) {
                clearInterval(waiting);
                fit();
            }
        }, 50);

        return () => {
            clearInterval(waiting);
            observer.current?.disconnect();
        };
    }, [html, fit]);

    return (
        <iframe
            ref={frame}
            title={title}
            // No scripts. Same origin only so its height can be read and its
            // own images load; links open in a tab of their own.
            sandbox="allow-same-origin allow-popups allow-popups-to-escape-sandbox"
            referrerPolicy="no-referrer"
            srcDoc={page(html)}
            onLoad={fit}
            // The page is light: a mail's dark colours would stand apart on it.
            style={{ height, colorScheme: 'light' }}
            className="block w-full border-0 bg-white"
        />
    );
}

const page = (
    html: string,
) => `<!doctype html><html><head><meta charset="utf-8">
<meta http-equiv="Content-Security-Policy" content="default-src 'none'; img-src ${window.location.origin}; style-src 'unsafe-inline'">
<meta name="color-scheme" content="light">
<base target="_blank">
<style>
html{overflow-y:hidden;overflow-x:auto}
body{margin:0;display:flow-root;font:14px/1.5 Arial,Helvetica,sans-serif;color:#222;background:#fff;overflow-wrap:break-word}
img{max-width:100%}
</style></head><body>${html}</body></html>`;
