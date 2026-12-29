// Reads a pay code from a picture (ADR 0059). The only file that knows which
// QR library we use: it has one maintainer, so to replace it, change this file
// and nothing else. It loads only when Scan code is pressed, so if it ever
// fails to load or breaks, the counter page and the typed code still work.
import decodeQR from 'qr/decode.js';

/**
 * @param {ImageData} picture
 * @returns {{ code: string | null, other: boolean }} the 6 characters, or
 *   other: true when there is a QR code but not one of ours.
 */
export const readPayCode = (picture) => {
    let text;
    try {
        text = decodeQR(picture);
    } catch {
        return { code: null, other: false };   // the library throws when it finds no code
    }
    const code = /^LG:([A-Z2-9]{6})$/.exec(text)?.[1] ?? null;
    return { code, other: code === null };
};
