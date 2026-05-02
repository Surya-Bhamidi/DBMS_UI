import os

file_path = 'index.html'
with open(file_path, 'r', encoding='utf-8') as f:
    content = f.read()

# Replace fonts
content = content.replace('family=Syne:wght@400;500;600;700;800&family=Instrument+Serif:ital@0;1', 'family=Outfit:wght@400;500;600;700;800&family=Space+Grotesk:wght@500;700')
content = content.replace("'Syne', sans-serif", "'Outfit', sans-serif")
content = content.replace("'Instrument Serif', serif", "'Space Grotesk', sans-serif")

# Increase font sizes for readability
content = content.replace('font-size: 13px;', 'font-size: 15px;')
content = content.replace('font-size: 11px;', 'font-size: 13px;')
content = content.replace('font-size: 9px;', 'font-size: 11px;')
content = content.replace('font-size: 14px;', 'font-size: 16px;')

with open(file_path, 'w', encoding='utf-8') as f:
    f.write(content)

print("Fonts updated successfully.")
