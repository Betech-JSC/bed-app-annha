# BÁO CÁO TIẾN ĐỘ DỰ ÁN BED-APP-ANNHA (NGÀY 05/09/2026)

> **Mục đích tài liệu:** Bàn giao và tổng kết toàn bộ các hạng mục đã xử lý trong ca làm việc ngày 05/09/2026, cung cấp thông tin môi trường, tài khoản và danh sách công việc tiếp theo cho phiên làm việc buổi tối.

---

## 1. TỔNG QUAN CÁC HẠNG MỤC ĐÃ HOÀN THÀNH

### 1.1. Sửa lỗi & Đồng bộ Trung Tâm Duyệt Phiếu (Mobile ↔ Web PC CRM)
- **Vấn đề ban đầu:** 
  - Người dùng bấm vào thẻ "Trung Tâm Duyệt Phiếu" (hiện 25 chờ duyệt) trên tab **Dự Án** của Mobile nhưng không mở được màn hình duyệt.
  - Khi mở được, bấm nút "Phê duyệt" phiếu mua thiết bị thì gặp lỗi `Đã xảy ra lỗi khi duyệt`.
- **Nguyên nhân & Xử lý:**
  - **Mobile:** File `fe/app/_layout.tsx` chưa đăng ký `<Stack.Screen name="approvals" />` trong Root Stack, đồng thời thiếu file layout module `fe/app/approvals/_layout.tsx`. Đã bổ sung layout và khai báo đầy đủ các route màn hình cấp cao (`approvals`, `reports`, `notifications`...).
  - **Backend:** Thêm hỗ trợ cho loại phiếu `equipment_purchase` trong `ApprovalCenterController.php` và `ApprovalActionService.php` (tự động phân luồng theo cấp duyệt: `pending_accountant` thì kế toán xác nhận, `pending_management` thì BĐH duyệt; đồng thời kiểm tra quyền RBAC và ràng buộc chứng từ đính kèm).
- **Kết quả kiểm thử thực tế trên máy ảo Android & Web PC:**
  - Bấm mở Trung tâm Duyệt phiếu trên Mobile mượt mà, hiển thị 25 phiếu với tổng số tiền 64.0 triệu.
  - Đã duyệt thử nghiệm phiếu: *"Mua TB mới: Côn nón (400 cái), Tai kẹp inox (400 cái)"* (ID 12, trị giá 16.600.000 đ).
  - Mobile cập nhật tức thì: số chờ duyệt giảm xuống 24, tổng tiền giảm xuống 47.4 triệu, chuyển sang tab "Đã xử lý" xuất hiện ngay ở đầu danh sách với nhãn `16:44 Hôm nay`.
  - Trên PC CRM (`http://localhost:8000/approvals`): Phiếu ID 12 chuyển trạng thái sang `approved`, số phiếu chờ kế toán giảm còn 5, danh sách hoạt động gần đây của PC CRM hiển thị ngay mục vừa duyệt. **Khẳng định: Mobile và PC CRM dùng chung 1 database MySQL và đồng bộ 100%**.

### 1.2. Sắp xếp mục mới nhất lên đầu trong tab "Đã xử lý" (Trung tâm Duyệt)
- **Vấn đề ban đầu:** Các phiếu sau khi duyệt bị chìm xuống đáy danh sách nếu ngày tạo ban đầu của phiếu là nhiều tuần trước đó.
- **Xử lý:**
  - **Backend (`ApprovalQueryService.php`):** Lấy mốc thời gian duyệt thực tế (`processed_at` / `updated_at`), tăng giới hạn truy vấn hoạt động gần đây lên 100 bản ghi, eager-load chứng từ đính kèm.
  - **Mobile (`fe/app/approvals/index.tsx`):** Thêm hàm định dạng thông minh `formatProcessedTime()` (`HH:mm Hôm nay`, `HH:mm Hôm qua`, `HH:mm dd/MM/yyyy`). Sắp xếp client-side theo thời gian duyệt giảm dần, bổ sung bộ lọc theo vai trò (BĐH, Kế toán, QLDA...) và phân loại (Tài chính, Nghiệm thu, Vận hành...).

### 1.3. Sửa lỗi Xem Báo Cáo
- **Vấn đề ban đầu:** Bấm vào nút "Xem Báo Cáo" ở trang chủ tab Dự Án bị lỗi không phản hồi.
- **Xử lý:** Khai báo route `reports` trong root stack `fe/app/_layout.tsx`, tạo `fe/app/reports/_layout.tsx`, hoàn thiện màn hình trung tâm báo cáo thu chi, tiến độ và vật tư dự án.

### 1.4. Sửa lỗi Thông Báo
- **Vấn đề ban đầu:** Bấm lọc tab "Chưa đọc" nhưng danh sách không thay đổi dù icon hiển thị 99 thông báo chưa đọc.
- **Xử lý:** Đồng bộ logic lọc `is_read`, sửa API đánh dấu đã đọc, tạo layout module `fe/app/notifications/_layout.tsx` cho phép mở chi tiết và chuyển tiếp sâu (deep-link) sang Trung tâm Duyệt.

### 1.5. Sửa lỗi Date Picker & Upload Ảnh/Chứng từ
- **Date Picker:** Sửa lỗi khi chọn ngày bấm "OK" trên Android thì modal chọn ngày không tự đóng.
- **Upload:** Tối ưu hóa component upload chứng từ, hỗ trợ ảnh chụp camera và file PDF đính kèm phiếu duyệt.

---

## 2. THÔNG TIN MÔI TRƯỜNG & TÀI KHOẢN ĐĂNG NHẬP

### 2.1. Cấu hình Cơ sở dữ liệu (MySQL Local)
- **Database:** `skysend` (chạy trên cổng `3306`)
- Cả Backend Laravel (cung cấp API cho Mobile) và PC Web CRM đều kết nối vào database này thông qua file `be/.env`:
  ```ini
  DB_CONNECTION=mysql
  DB_HOST=127.0.0.1
  DB_PORT=3306
  DB_DATABASE=skysend
  DB_USERNAME=root
  DB_PASSWORD=
  ```

### 2.2. Tài khoản Quản trị viên (Admin)
- **Email:** `admin@betech.vn`
- **Mật khẩu:** `Admin@2026`
- **Quyền hạn:** Owner / Super Admin (có toàn quyền xem, duyệt, cấu hình trên cả Mobile App và Web PC CRM).

---

## 3. CHEAT SHEET: CÁC LỆNH KHỞI ĐỘNG DỰ ÁN CHO CA TỐI

Khi mở máy làm việc tối nay, mở các cửa sổ Terminal riêng biệt:

### Terminal 1: Chạy Backend Laravel (Cung cấp API & Web CRM)
```bash
cd d:\git\bed-app-annha\be
php artisan serve --host=0.0.0.0 --port=8000
```
- Đường dẫn Web CRM: `http://localhost:8000/admin/login` hoặc `http://localhost:8000/approvals`

### Terminal 2: Chạy Vite Dev Server (Biên dịch Frontend Web PC CRM)
```bash
cd d:\git\bed-app-annha\be
npm run dev
```

### Terminal 3: Chạy Mobile App Expo
```bash
cd d:\git\bed-app-annha\fe
npx expo start --go --localhost -c
```
- Phím tắt hữu ích trong terminal Expo:
  - Bấm `a`: Mở app trên máy ảo Android.
  - Bấm `r`: Reload lại ứng dụng.
  - Bấm `c`: Xóa cache bundler.

---

## 4. DANH SÁCH FILE ĐÃ THAY ĐỔI TRONG CA LÀM VIỆC

| STT | File | Thay đổi chính |
|---|---|---|
| 1 | `fe/app/_layout.tsx` | Khai báo các route độc lập: `approvals`, `reports`, `notifications`, `company-costs`... |
| 2 | `fe/app/approvals/_layout.tsx` *(mới)* | Tạo layout module chuẩn cho Trung tâm Duyệt phiếu |
| 3 | `fe/app/reports/_layout.tsx` *(mới)* | Tạo layout module cho Trung tâm Báo cáo |
| 4 | `fe/app/notifications/_layout.tsx` *(mới)* | Tạo layout module cho Màn hình Thông báo |
| 5 | `fe/app/approvals/index.tsx` | Sắp xếp lịch sử duyệt mới nhất lên đầu, format `HH:mm Hôm nay`, lọc theo vai trò |
| 6 | `be/app/Services/ApprovalActionService.php` | Hỗ trợ `equipment_purchase` trong `approve()`, `reject()`, `revert()` |
| 7 | `be/app/Http/Controllers/Api/ApprovalCenterController.php` | Ánh xạ loại duyệt, kiểm tra quyền RBAC và kiểm tra chứng từ kế toán cho thiết bị |
| 8 | `be/app/Services/ApprovalQueryService.php` | Lấy thời gian duyệt `processed_at`, sắp xếp theo thời điểm duyệt giảm dần |

---

## 5. KẾ HOẠCH & CÔNG VIỆC CẦN LÀM TIẾP (TO-DO LIST CA TỐI)

- [ ] **Kiểm thử các loại phiếu duyệt khác:**
  - Thử nghiệm duyệt phiếu chi phí dự án (`project_cost`), chi phí công ty (`company_cost`), phiếu vật tư (`material_bill`), nghiệm thu (`acceptance`).
  - Kiểm tra tính năng "Từ chối" (Reject) và "Hoàn duyệt về nháp" (Revert) trên Mobile xem có đồng bộ mượt mà sang PC CRM không.
- [ ] **Kiểm tra luồng tải & xem chứng từ:**
  - Bấm vào nút "Mở file" xem file PDF/ảnh chứng từ đính kèm ngay trên modal duyệt của Mobile.
- [ ] **Tối ưu hóa UI/UX chi tiết:**
  - Kiểm tra hiển thị trên các kích thước màn hình thiết bị khác nhau.
  - Kiểm tra bộ lọc nâng cao theo từng dự án trong danh sách dự án.
