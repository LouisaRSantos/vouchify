// A proof file as it is uploaded, on the filing form and on a customer's request screen.
export const MAX_BYTES = 2 * 1024 * 1024; // the same as RequestPhotoController

// A photo, scaled down so the DR text stays readable and the file stays small. Always saved as a JPEG.
export async function shrink(file) {
    const bmp = await createImageBitmap(file);
    const k = Math.min(1, 1600 / Math.max(bmp.width, bmp.height));
    const c = Object.assign(document.createElement('canvas'), { width: Math.round(bmp.width * k), height: Math.round(bmp.height * k) });
    const g = c.getContext('2d');
    g.fillStyle = '#fff'; // a PNG's see-through parts would turn black
    g.fillRect(0, 0, c.width, c.height);
    g.drawImage(bmp, 0, 0, c.width, c.height);
    bmp.close();
    return new Promise((ok, no) => c.toBlob((b) => (b ? ok(b) : no()), 'image/jpeg', 0.8));
}
