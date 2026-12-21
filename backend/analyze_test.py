with open('test_output.txt', 'r', errors='replace') as f:
    content = f.read()
    
# Find the test result summary line
import re
# Print lines that contain test results
for i, line in enumerate(content.split('\n')):
    if 'test_' in line and ('Error' in line or 'FAIL' in line):
        # Print context
        start = max(0, i-1)
        end = min(len(content.split('\n')), i+2)
        for j in range(start, end):
            print(f'{j}: {content.split(chr(10))[j]}')
        print('---')
