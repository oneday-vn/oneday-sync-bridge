# OneDay Sync Bridge (WordPress Plugin + Python MCP Server)

> **Đồng bộ code WordPress từ Local lên Live an toàn bằng SHA-256 & MCP Server (không cần FTP/SSH mỗi lần sửa).**  
> Phát triển miễn phí bởi **[OneDay Software (oneday.vn)](https://oneday.vn/ai-skills-plugins/)** — Chuyên Mobile App, AI Skills/Plugins (MCP) & Giải pháp AI Doanh nghiệp.

## Tính năng chính
- **WordPress REST API Bridge (`oneday-sync-bridge.php`):**
  - Xác thực bằng Token 64-hex (`hash_equals`) sinh ngẫu nhiên khi kích hoạt plugin.
  - Whitelist đường dẫn chặt chẽ: chỉ cho phép ghi vào child theme đang kích hoạt, `uploads/<năm>`, `llms.txt`, `llms-full.txt`, `manifest.json`.
  - Kiểm tra toàn vẹn file bằng **SHA-256** trước khi ghi.
  - Tự động tạo/cập nhật bài viết & trang (`post`/`page`), Yoast SEO (`_yoast_wpseo_title`, `_yoast_wpseo_metadesc`), Polylang, Featured Image và tự động thay URL local sang domain live.
  - Tự động flush rewrite rules & reset OPcache sau khi đồng bộ.
- **Python CLI & Stdio MCP Server (`oneday_sync_mcp.py`):**
  - Không phụ thuộc thư viện ngoài (chỉ dùng Python Standard Library).
  - Hỗ trợ giao thức **MCP (Model Context Protocol)** để AI Agent (Antigravity, Claude Code, Cursor...) tự động đẩy bài viết, template, `llms.txt` từ local lên live.

## Cài đặt nhanh

### 1. Cài đặt WordPress Plugin
1. Copy thư mục `wordpress-plugin/oneday-sync-bridge/` vào `wp-content/plugins/` trên site WordPress live (hoặc nén `.zip` và upload qua **Plugins -> Add New**).
2. Kích hoạt plugin **OneDay Sync Bridge**.
3. Vào **Settings -> OneDay Sync** để lấy **Site URL**, **Theme Slug**, và **Sync Secret Token**.

### 2. Cấu hình MCP / CLI trên máy Local
1. Copy `.oneday_sync.example.json` thành `.oneday_sync.json` (đã được ignore trong `.gitignore`).
2. Điền `site_url`, `token`, `local_wp_root`, `theme_slug`.
3. Chạy kiểm tra qua CLI:
   ```bash
   python mcp-server/oneday_sync_mcp.py status
   python mcp-server/oneday_sync_mcp.py push-theme
   ```
4. Hoặc kết nối làm **Stdio MCP Server** trong Antigravity / Claude / Cursor:
   ```json
   {
     "mcpServers": {
       "oneday-sync": {
         "command": "python",
         "args": ["/path/to/oneday_sync_mcp.py", "--mcp"],
         "env": {
           "ONEDAY_SYNC_CONFIG": "/path/to/.oneday_sync.json"
         }
       }
     }
   }
   ```

## Bảo mật
- Tuyệt đối không commit file `.oneday_sync.json` lên Git.
- Có thể tạo lại Token bất kỳ lúc nào trong **WP Admin -> Settings -> OneDay Sync**.

---
Phát triển bởi **Công ty TNHH Giải pháp Doanh nghiệp OneDay** — [https://oneday.vn](https://oneday.vn)
