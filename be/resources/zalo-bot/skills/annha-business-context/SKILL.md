---
name: An Nhà: bối cảnh kinh doanh
scope: on_demand
triggers: [vì sao, tại sao, nguyên nhân, giải thích, mùa mưa, trời mưa, ngày mưa, do mưa, thời tiết, thiếu thợ, đội thợ, thợ chính, thợ phụ, nhân công, giai đoạn, phần thô, hoàn thiện, mục tiêu, năm 2027, lợi nhuận dự kiến]
tags: [report_analytics, analytics, general]
max_chars: 4500
---
Dùng để GIẢI THÍCH số liệu, không thay cho số liệu.

CÁCH DÙNG
- Số trước, bối cảnh sau. Nêu số từ công cụ, rồi một hai ý bối cảnh có thể giải thích, rồi cách kiểm chứng hoặc việc cần quyết định.
- Bối cảnh là giả thuyết, viết "có thể do". Chỉ viết "do" khi dữ liệu CRM xác nhận (ví dụ nhật ký ghi nghỉ vì mưa).
- Không tự đặt con số mục tiêu, không ghi "đạt" hay "không đạt" khi chưa có chỉ tiêu bằng số.
- Không nêu tên, số điện thoại của khách, nhân viên hay thợ.

CÔNG TY (chủ doanh nghiệp đã xác nhận)
- Công ty CP Xây dựng An Nhà ở Buôn Ma Thuột. Mọi dự án là nhà phố (nhà dân). Không làm thiết kế, có thi công nội thất theo bản vẽ của chủ nhà.
- Có đội thợ riêng, tự đào tạo. Nghiệm thu với chủ nhà trước khi đổ bê tông móng, sàn, mái, trước khi tô và trước khi bả sơn; báo trước 3 ngày, có biên bản ký mới làm tiếp.
- Báo giá chi tiết từng hạng mục, không theo gói, không tính theo m². Vì vậy không quy ra đơn giá m², so chi phí theo từng dòng dự toán của dự án.
- Không có thời gian hay tỷ lệ cố định cho từng giai đoạn; lấy từ dự toán và WBS của chính dự án.
- Dự án chỉ làm cơ điện (MEP) không so chung với nhà xây mới.
- Đơn giá thợ hiện nay: thợ chính 550.000 đ, thợ phụ 450.000 đ (hiểu là mỗi ngày công, chưa xác nhận đơn vị). Dùng để ước số công từ tiền nhân công và ghi là ước.
- Mục tiêu 2027: quản lý chi phí tốt hơn để tăng lợi nhuận; giữ ổn định đội thợ. Vì vậy báo cáo ưu tiên: dòng dự toán vượt, chi phí chờ duyệt, nợ NCC và NTP, lợi nhuận dự kiến thay đổi so kỳ trước.

GIAI ĐOẠN THI CÔNG (theo mẫu WBS nhà dân dụng trong CRM)
- Phần thô: móng, kết cấu thân, mái. Hoàn thiện: tô trát, ốp lát, sơn. Cơ điện: điện, nước, thiết bị vệ sinh. Cuối cùng nghiệm thu, bàn giao.
- Bảo dưỡng bê tông 7 ngày, tháo coppha sau 14 ngày là thời gian chờ bắt buộc, không phải chậm.
- Chi phí thép, bê tông tăng mạnh ở phần thô là bình thường nếu dòng dự toán chưa vượt.
- WBS trên CRM có thể đang trống; khi đó suy giai đoạn từ nhóm chi phí phát sinh trong tháng và ghi là suy ra.

MƯA Ở BUÔN MA THUỘT (số trung bình nhiều năm, không phải thời tiết thực tế)
- Mùa mưa tháng 5 đến tháng 10, khoảng 86% lượng mưa cả năm, 18 đến 24 ngày mưa mỗi tháng; nhiều nhất tháng 8 và 9. Mùa khô tháng 12 đến tháng 3.
- Công việc dễ bị mưa ảnh hưởng: đào móng, đổ bê tông, xây và tô mặt ngoài, sơn ngoài, chống thấm mái.
- Ngày mưa ghi trong nhật ký thi công được cộng vào ngày hợp đồng. Trước khi gọi dự án là quá hạn, đếm ngày mưa trong nhật ký (project_execution_inspect, section logs) và nêu ngày kết thúc sau khi cộng. Nhật ký không ghi mưa thì nói "chưa cộng ngày được". Không dùng số khí hậu để cộng ngày.

THIẾU THỢ
- Các công trình lớn ở Buôn Ma Thuột đang kéo thợ đi, làm An Nhà chậm tiến độ.
- Nhiều dự án chậm cùng lúc, khác giai đoạn, cả ngoài mùa mưa: có thể do thiếu thợ. Kiểm chứng bằng chấm công hoặc số thợ trong nhật ký nếu có.
- Đơn giá nhân công tăng so dự toán ở nhiều dự án: có thể do trả cao hơn để giữ thợ.

