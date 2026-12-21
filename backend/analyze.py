import sys
import os

sys.stdout.reconfigure(encoding='utf-16')

# Change to the directory where the file is
os.chdir('D:\\xampp\\htdocs\\CHproject\\backend')

with open('test_output.txt', 'r', encoding='utf-16') as f:
    content = f.read()

lines = content.split('\n')
for i, line in enumerate(lines):
    if 'Error' in line or 'FAIL' in line or '1)' in line or '2)' in line or '3)' in line:
        print(f'Line {i}: {line.strip()[:200]}')
