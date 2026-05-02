import re

with open('index.html', 'r') as f:
    content = f.read()

new_root = """    :root {
      --ink: #ffffff;
      --ink2: #e2e8f0;
      --ink3: #94a3b8;
      --surface: rgba(15, 23, 42, 0.65);
      --surface2: rgba(30, 41, 59, 0.6);
      --surface3: rgba(51, 65, 85, 0.5);
      --border: rgba(255, 255, 255, 0.08);
      
      --amber: #f59e0b;
      --amber2: #fbbf24;
      --amber-lt: rgba(245, 158, 11, 0.2);
      
      --teal: #10b981;
      --teal-lt: rgba(16, 185, 129, 0.2);
      
      --rose: #f43f5e;
      --rose-lt: rgba(244, 63, 94, 0.2);
      
      --blue: #3b82f6;
      --blue-lt: rgba(59, 130, 246, 0.2);
      
      --r: 16px;
      --r2: 24px;
      --shadow: 0 8px 32px rgba(0, 0, 0, 0.4);
      --shadow2: 0 12px 48px rgba(0, 0, 0, 0.6);
      --glass-blur: blur(20px);
    }
"""

content = re.sub(r':root\s*\{[^}]+\}', new_root.strip(), content)

new_body = """body {
      font-family: 'Outfit', sans-serif;
      background: #09090b;
      background-image: 
        radial-gradient(circle at 0% 0%, rgba(59, 130, 246, 0.15) 0%, transparent 40%),
        radial-gradient(circle at 100% 0%, rgba(244, 63, 94, 0.15) 0%, transparent 40%),
        radial-gradient(circle at 100% 100%, rgba(16, 185, 129, 0.15) 0%, transparent 40%),
        radial-gradient(circle at 0% 100%, rgba(245, 158, 11, 0.15) 0%, transparent 40%);
      background-attachment: fixed;
      color: var(--ink);
      min-height: 100vh;
      overflow-x: hidden;
    }"""
content = re.sub(r'body\s*\{[^}]+\}', new_body, content, count=1)

content = content.replace('.card {', '.card {\n      backdrop-filter: var(--glass-blur);\n      -webkit-backdrop-filter: var(--glass-blur);\n      border: 1px solid rgba(255, 255, 255, 0.1);')
content = content.replace('.stat {', '.stat {\n      backdrop-filter: var(--glass-blur);\n      -webkit-backdrop-filter: var(--glass-blur);\n      border: 1px solid rgba(255, 255, 255, 0.1);')
content = content.replace('.sidebar {', '.sidebar {\n      backdrop-filter: var(--glass-blur);\n      -webkit-backdrop-filter: var(--glass-blur);\n      border-right: 1px solid rgba(255, 255, 255, 0.1);')
content = content.replace('header {', 'header {\n      background: rgba(9, 9, 11, 0.7);\n      backdrop-filter: blur(20px);')

with open('index.html', 'w') as f:
    f.write(content)

print("UI revamped successfully.")
