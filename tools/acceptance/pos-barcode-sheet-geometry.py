"""Independently decode the first real EAN-13 symbol from PDF vector rectangles."""
import sys
import fitz

doc = fitz.open(sys.argv[1])
assert len(doc) > 1
page = doc[0]
assert abs(page.rect.width - 595.28) < .1 and abs(page.rect.height - 841.89) < .1
rects = [drawing['rect'] for drawing in page.get_drawings() if drawing['fill'] == (0., 0., 0.)]
first = [rect for rect in rects if rect.x0 > page.rect.width / 2][:30]
start, end = min(r.x0 for r in first), max(r.x1 for r in first)
width = end - start
assert abs(width - 250 * .75) < .02
module = width / 95
assert page.rect.width - end >= 10 * module
assert abs(first[0].height - 50 * .75) < .02
bits = ['0'] * 95
for rect in first:
    a = round((rect.x0 - start) / module)
    b = round((rect.x1 - start) / module)
    for i in range(a, b):
        bits[i] = '1'
bits = ''.join(bits)
L = ['0001101','0011001','0010011','0111101','0100011','0110001','0101111','0111011','0110111','0001011']
R = [''.join('1' if x == '0' else '0' for x in value) for value in L]
G = [value[::-1] for value in R]
parity = ['LLLLLL','LLGLGG','LLGGLG','LLGGGL','LGLLGG','LGGLLG','LGGGLL','LGLGLG','LGLGGL','LGGLGL']
assert bits[:3] == '101' and bits[45:50] == '01010' and bits[-3:] == '101'
left = [bits[3 + i * 7:10 + i * 7] for i in range(6)]
right = [bits[50 + i * 7:57 + i * 7] for i in range(6)]
kind = ''.join('L' if code in L else 'G' for code in left)
value = str(parity.index(kind)) + ''.join(str((L if code in L else G).index(code)) for code in left) + ''.join(str(R.index(code)) for code in right)
assert value == '5901234123457', value
# Adjacent symbol must leave its own quiet space as well as ours.
neighbors = [r for r in rects if r.y0 == first[0].y0 and r.x1 < start]
assert start - max(r.x1 for r in neighbors) >= 20 * module
text = '\n'.join(page.get_text() for page in doc)
assert '5901234123457' in text and 'http://' not in text and 'https://' not in text
print('PASS: EAN-13 decoded from PDF vector bars; exact width/height, quiet zones, multi-page A4 and no URL text')
