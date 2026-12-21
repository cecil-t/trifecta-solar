"""Prepare a photo: image bytes on stdin, a JPEG on stdout.

Turns iPhone HEIC (and any format Pillow reads) into JPEG and applies the camera's rotation.
For the bill reader it also shrinks the long edge to at most MAX_EDGE pixels: Claude downsizes
larger images anyway, so a bigger image only costs more. With --full (photos filed to Google
Drive) it keeps the full size and the photo's other EXIF data, such as the date taken. Runs in the
WeasyPrint venv (/opt/pdf), which has Pillow and pillow-heif. Exit code 2 with a message on stderr
when the image can't be read.
"""
import io
import sys

from PIL import Image, ImageOps

MAX_EDGE = 1568

try:
	from pillow_heif import register_heif_opener
	register_heif_opener()
except ImportError:
	pass  # HEIC then fails below with a clear message; other formats still work


def main() -> int:
	full = '--full' in sys.argv[1:]
	data = sys.stdin.buffer.read()
	try:
		img = Image.open(io.BytesIO(data))
		img = ImageOps.exif_transpose(img)
	except Exception as exc:  # noqa: BLE001 - any unreadable image gets the same answer
		print('Could not read the image: ' + str(exc), file=sys.stderr)
		return 2
	if img.mode not in ('RGB', 'L'):
		img = img.convert('RGB')
	out = io.BytesIO()
	if full:
		exif = img.getexif()
		exif[0x0112] = 1  # already rotated above
		img.save(out, 'JPEG', quality=92, exif=exif.tobytes())
	else:
		img.thumbnail((MAX_EDGE, MAX_EDGE), Image.LANCZOS)
		img.save(out, 'JPEG', quality=88, optimize=True)
	sys.stdout.buffer.write(out.getvalue())
	return 0


if __name__ == '__main__':
	sys.exit(main())
