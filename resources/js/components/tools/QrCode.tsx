import { useMemo } from 'react';
import qrcode from 'qrcode-generator';

/**
 * A QR code drawn in the browser (Tools, v1.56.0). The value is a secret link with its key, so it must never be
 * sent to a service that draws QR codes. Always dark on white with a quiet zone, also in dark mode: scanners need it.
 */
export function QrCode({ value, size = 184, label }: { value: string; size?: number; label: string }) {
    const code = useMemo(() => {
        try {
            const qr = qrcode(0, 'M');
            qr.addData(value, 'Byte');
            qr.make();
            const count = qr.getModuleCount();
            const quiet = 4;
            let path = '';
            for (let row = 0; row < count; row++) {
                for (let col = 0; col < count; col++) {
                    if (qr.isDark(row, col)) path += `M${col + quiet} ${row + quiet}h1v1h-1z`;
                }
            }
            return { path, total: count + quiet * 2 };
        } catch {
            return null; // longer than a QR code can hold: the link itself is still shown
        }
    }, [value]);

    if (!code) return null;

    return (
        <svg role="img" aria-label={label} viewBox={`0 0 ${code.total} ${code.total}`} width={size} height={size} shapeRendering="crispEdges" className="rounded-lg border border-border">
            <rect width={code.total} height={code.total} fill="#ffffff" />
            <path d={code.path} fill="#000000" />
        </svg>
    );
}
