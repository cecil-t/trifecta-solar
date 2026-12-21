"""Keep the first pages of a PDF: PDF bytes on stdin, a PDF of at most N pages on stdout.

An uploaded project document (a long planset, say) is identified from its first pages, so only
those go to Claude. Usage: pdf_head.py N. Runs in the WeasyPrint venv (/opt/pdf), which has
pypdf. Exit code 2 with a message on stderr when the PDF can't be read; exit code 3 when it
already has N pages or fewer (send it whole).
"""
import io
import sys

from pypdf import PdfReader, PdfWriter


def main() -> int:
	try:
		keep = max(1, int(sys.argv[1]))
	except (IndexError, ValueError):
		print('Usage: pdf_head.py N', file=sys.stderr)
		return 2
	try:
		reader = PdfReader(io.BytesIO(sys.stdin.buffer.read()))
		total = len(reader.pages)
	except Exception as exc:  # noqa: BLE001 - any unreadable PDF gets the same answer
		print('Could not read the PDF: ' + str(exc), file=sys.stderr)
		return 2
	if total <= keep:
		return 3
	writer = PdfWriter()
	for page in reader.pages[:keep]:
		writer.add_page(page)
	out = io.BytesIO()
	writer.write(out)
	sys.stdout.buffer.write(out.getvalue())
	print(str(total), file=sys.stderr)
	return 0


if __name__ == '__main__':
	sys.exit(main())
