# OneDay Sync Bridge (WordPress Plugin + Python MCP Server)

> **Đồng bộ mã nguồn & nội dung WordPress từ máy Local lên Live an toàn bằng Token + SHA-256 & MCP Server (không cần mở FTP/SSH mỗi lần chỉnh sửa).**  
> Dùng được cho **mọi website WordPress** và **mọi child theme** — phát triển miễn phí bởi **[OneDay Software (oneday.vn)](https://oneday.vn/ai-skills-plugins/)**.

---

## 1. Dùng làm gì?
- **Đồng bộ file từ Local lên Live trong 1 lệnh:** Đẩy nhanh các file thay đổi trong child theme đang kích hoạt (`wp-content/themes/<theme-cua-ban>/`), thư mục ảnh (`wp-content/uploads/<năm>/`), `llms.txt`, `llms-full.txt`, `manifest.json`.
- **Đăng/cập nhật bài viết & trang tự động qua AI Agent (MCP):** AI Agent (Antigravity, Claude Code, Cursor...) có thể tạo/cập nhật `post` hoặc `page`, tự động gắn **Yoast SEO Title/Meta**, **Polylang language**, **Featured Image**, và **tự động đổi URL localhost sang domain live**.
- **An toàn cao:** Xác thực bằng Token ngẫu nhiên 64 ký tự hex (`hash_equals`), kiểm tra toàn vẹn file bằng **SHA-256**, whitelist chặt chẽ đường dẫn được phép ghi (không thể ghi đè `wp-config.php` hay core WordPress).

---

## 2. Cài đặt & Cấu hình

### Bước 1: Cài đặt Plugin lên WordPress Live
1. Tải thư mục `wordpress-plugin/oneday-sync-bridge/` (hoặc nén thành file `oneday-sync-bridge.zip`).
2. Vào **WP Admin -> Plugins -> Add New -> Upload Plugin** (hoặc copy vào `wp-content/plugins/oneday-sync-bridge/`), sau đó bấm **Activate**.
3. Vào **Settings -> OneDay Sync** để lấy 3 thông số:
   - **Site URL** (ví dụ: `https://example.com`)
   - **Active Theme Slug** (ví dụ: `astra-child` hoặc `flatsome-child`)
   - **Sync Secret Token**

### Bước 2: Cấu hình file `.oneday_sync.json` trên máy Local
1. Copy file `.oneday_sync.example.json` thành `.oneday_sync.json` (đã có trong `.gitignore` để không bị lộ token).
2. Điền thông tin website của bạn:

```json
{
  "site_url": "https://example.com",
  "token": "dan-token-64-ky-tu-lay-tu-wp-admin",
  "local_wp_root": "D:/laragon/www/example.com",
  "theme_slug": "astra-child",
  "local_urls": [
    "http://localhost/example.com",
    "http://localhost:8080/example.com"
  ]
}
```

### Bước 3 (Tùy chọn): Kết nối làm MCP Server cho AI Agent
Thêm đoạn sau vào file cấu hình MCP của **Antigravity / Claude Desktop / Cursor**:

```json
{
  "mcpServers": {
    "oneday-sync": {
      "command": "python",
      "args": ["D:/path/to/oneday-sync-bridge/mcp-server/oneday_sync_mcp.py", "--mcp"],
      "env": {
        "ONEDAY_SYNC_CONFIG": "D:/path/to/your-project/.oneday_sync.json"
      }
    }
  }
}
```

*(Yêu cầu Python 3.8+ — không cần `pip install` bất kỳ thư viện ngoài nào).*

---

## 3. Cách thực hiện & Ví dụ mẫu

### Cách A: Chạy bằng dòng lệnh (CLI)
Mở terminal tại thư mục chứa `.oneday_sync.json` và chạy:

```bash
# 1. Kiểm tra kết nối và xem những file nào ở local khác với bản live
python mcp-server/oneday_sync_mcp.py status

# 2. Chỉ đẩy những file đã thay đổi trong child theme và llms.txt (tự flush rewrite rules & OPcache)
python mcp-server/oneday_sync_mcp.py push-theme

# 3. Đẩy toàn bộ file trong child theme (bỏ qua so sánh MD5)
python mcp-server/oneday_sync_mcp.py push-theme --force

# 4. Đẩy ảnh mới trong wp-content/uploads/2026 lên live
python mcp-server/oneday_sync_mcp.py push-uploads --subdir 2026
```

**Kết quả mẫu khi chạy `status`:**
```json
{
  "remote_wp": "6.7.2",
  "remote_php": "8.2.18",
  "theme_slug": "astra-child",
  "local_tracked": 18,
  "changed_or_new": [
    "wp-content/themes/astra-child/style.css",
    "llms.txt"
  ]
}
```

### Cách B: Gọi qua AI Agent (MCP Tools)
Khi đã kết nối MCP Server, bạn chỉ cần ra lệnh cho AI bằng ngôn ngữ tự nhiên, ví dụ:
- *"Kiểm tra `oneday_sync_status` xem theme local có file nào chưa lên live, sau đó chạy `oneday_push_theme_and_llms`."*
- *"Dùng `oneday_sync_page_or_post` đăng bài viết mới với slug `huong-dan-geo-2026`, trạng thái `publish`, kèm Yoast Title và Meta Description."*

**Payload mẫu của tool `oneday_sync_page_or_post`:**
```json
{
  "post_type": "post",
  "slug": "huong-dan-toi-uu-geo-2026",
  "title": "Hướng dẫn tối ưu GEO để được AI trích dẫn năm 2026",
  "content": "<p>Nội dung HTML bài viết...</p>",
  "status": "publish",
  "categories": ["SEO & GEO"],
  "yoast_title": "Hướng dẫn tối ưu GEO 2026 cho doanh nghiệp",
  "yoast_desc": "Cách viết bài chuẩn Answer-First, bảng so sánh và FAQ Schema giúp website dễ được AI Overviews và ChatGPT trích dẫn.",
  "featured_path": "wp-content/uploads/2026/12/geo-guide.webp",
  "lang": "vi"
}
```

---

## 4. Lưu ý Bảo mật
- **Không** commit file `.oneday_sync.json` lên GitHub.
- Nếu nghi ngờ lộ Token, vào **WP Admin -> Settings -> OneDay Sync** và bấm **Regenerate Token** ngay lập tức.

---
Phát triển bởi **Công ty TNHH Giải pháp Doanh nghiệp OneDay** — [https://oneday.vn](https://oneday.vn)
