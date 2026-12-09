"""Статический PNG только из файла собственного Xvfb: без захвата/управления пользовательским desktop."""
import struct
import zlib


def chunk(kind, data):
    """Кодирует стандартный PNG chunk: длина, тип, содержимое и CRC32."""
    return struct.pack('>I', len(data)) + kind + data + struct.pack('>I', zlib.crc32(kind + data) & 0xffffffff)


def png_from_xwd(source, target):
    """Читает ограниченный TrueColor XWD нашего Xvfb (32bpp), сохраняет PNG standard library."""
    raw = source.read_bytes()
    if len(raw) < 100:
        return False
    header = struct.unpack_from('>25I', raw)
    size, version, pixmap, depth, width, height = header[:6]
    order, bpp, stride = header[7], header[11], header[12]
    if version != 7 or pixmap != 2 or depth not in (24, 32) or bpp != 32 or not 1 <= width <= 4096 or not 1 <= height <= 4096:
        return False
    if header[14:17] != (0xff0000, 0xff00, 0xff) or order not in (0, 1):
        return False
    start = size + header[19] * 12
    if start + height * stride > len(raw) or stride < width * 4:
        return False
    rows = bytearray()
    indices = (2, 1, 0) if order == 0 else (1, 2, 3)
    for row in range(height):
        rows.append(0)
        line = raw[start + row * stride:start + row * stride + width * 4]
        for pixel in range(width):
            offset = pixel * 4
            rows.extend(line[offset + index] for index in indices)
    png = b'\x89PNG\r\n\x1a\n' + chunk(b'IHDR', struct.pack('>2I5B', width, height, 8, 2, 0, 0, 0))
    png += chunk(b'IDAT', zlib.compress(rows)) + chunk(b'IEND', b'')
    target.write_bytes(png)
    return True
