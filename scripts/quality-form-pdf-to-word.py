import sys

import pymupdf
from pdf2docx import Converter


def convert(source, destination):
    with pymupdf.open(source) as pdf:
        has_text = False
        for page in pdf:
            if page.get_text().strip():
                has_text = True
            elif page.get_image_info():
                return 3
        if not has_text:
            return 3

    converter = Converter(source)
    try:
        converter.convert(destination, ignore_page_error=False, multi_processing=False)
    finally:
        converter.close()

    return 0


if __name__ == "__main__":
    sys.exit(convert(*sys.argv[1:]))
