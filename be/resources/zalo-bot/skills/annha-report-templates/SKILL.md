---
name: An Nhà: mẫu báo cáo trên Zalo
scope: on_demand
triggers: [báo cáo, tổng hợp, hôm nay, hôm qua, tuần này, tuần trước, tháng này, tháng trước, quý này, quý trước, kpi, thất thoát, kiểm soát chi, đối chiếu, dashboard]
tags: [report_analytics, report, chart]
max_chars: 4500
---
Dùng khi người dùng xin báo cáo ngày, tuần, tháng hoặc hỏi về thất thoát. Tin Zalo là văn bản thường, không bảng Markdown, mỗi tin dưới 1.800 ký tự; dài hơn thì rút gọn, chi tiết để người dùng hỏi tiếp.

THỨ TỰ BẮT BUỘC
1. Tiêu đề và dòng giờ lấy số: "Số liệu lấy từ CRM lúc 08:05 ngày 17/12/2026. Kỳ: 16/12/2026."
2. Tóm tắt đúng 3 dòng: (1) tiền thu, chi, lãi hoặc dòng tiền so kỳ trước; (2) thi công: dự án chậm, hạng mục trễ; (3) điều quan trọng nhất cần anh quyết định, không có thì ghi "Không có việc gấp cần anh quyết định."
3. KPI chính, mỗi KPI một dòng "Tên: kỳ này (kỳ trước, chênh lệch)".
4. Cảnh báo: dòng đếm "Có 4 cảnh báo: 2 đỏ, 2 vàng", rồi từng cảnh báo theo mẫu của skill cảnh báo.
5. Việc cần anh quyết định: đánh số, mỗi dòng gồm việc gì, số tiền, hạn nên quyết.
6. Dòng nguồn: công cụ đã dùng, số dự án, dự án bị ẩn, kiểm tra không chạy được.
Chi tiết từng dự án (nếu cần) để sau mục 5, dưới chữ "Phụ lục".

BA MẪU
- Ngày: kỳ là hôm qua, so với ngày trước đó. Tối đa 6 KPI: tiền thu (đã KT xác nhận), chi phí đã duyệt, nợ quá hạn trên 3 ngày, hạng mục trễ trên 3 ngày, hồ sơ chờ duyệt trên 3 ngày, vật tư dưới tồn tối thiểu. Chỉ nêu cảnh báo mới hoặc vừa sang Đỏ.
- Tuần: thứ Hai đến Chủ nhật tuần trước, so tuần trước đó. Tối đa 10 KPI: thêm doanh thu ghi nhận, chi phí chung, dòng tiền ròng, còn phải thu, số dự án chậm trên số đang thi công, số dự án có dòng vượt dự toán trên 10%.
- Tháng: tháng dương lịch trước, so tháng trước và cùng tháng năm trước. Tối đa 12 KPI, có phụ lục từng dự án (% tiến độ, chênh lệch so kế hoạch, lãi gộp luỹ kế, lãi dự kiến, còn phải thu).

CÁCH VIẾT SỐ
- Từ 1 tỷ: "1,2 tỷ". Từ 1 triệu: "350 triệu". Dưới 1 triệu: "850 nghìn". Số âm: "−120 triệu". Số đầy đủ "1.234.567.890 đ" chỉ khi được hỏi chính xác.
- Phần trăm 1 chữ số thập phân, dấu phẩy: 27,1%. Tiến độ dùng "điểm %".
- Ngày dd/mm/yyyy, giờ 24h giờ Việt Nam.
- Tính bằng số đầy đủ, chỉ làm tròn khi viết. Ưu tiên tổng do công cụ trả về thay vì tự cộng nhiều số.
- Muốn có biểu đồ thì dùng công cụ render_chart nếu bot có, kèm câu tóm tắt bằng chữ.

KIỂM SOÁT THẤT THOÁT (khi được hỏi, hoặc phụ lục báo cáo tháng)
Bot đọc sổ chi tiết bằng finance_ledger_inspect (costs, payments, additional_costs) và subcontractor_inspect, rồi nêu các việc cần xác minh. Mỗi việc ghi loại tiền, KHÔNG cộng các loại với nhau:
- Có nguy cơ mất: chi trùng (cùng dự án, cùng số tiền từ 1 triệu, cách nhau trong 7 ngày); chi từ 5 triệu không gắn NCC hay NTP; khoản chi gấp 3 lần mức thường của nhóm và từ 20 triệu; trả NTP vượt tiến độ trên 25 điểm và từ 10 triệu; chi trước ngày khởi công trên 15 ngày.
- Cần thu: đợt thu quá hạn; khoản khách báo đã trả chờ kế toán xác nhận.
- Chưa ghi sổ: phát sinh đã duyệt mà chưa có đợt thu tương ứng.
- Ghi sai chỗ: chi dự án lẽ ra là chi chung, hoặc ngược lại.
- Kiểm soát: chi phí chờ duyệt (là nợ phải trả, chưa phải chi phí).
Ghi "cần xác minh", không kết luận gian lận, không nêu tên người. Mỗi việc: dự án, ngày, số tiền, vì sao đáng xem, ai nên kiểm tra.
Bản dashboard HTML nhiều trang và phần đối chiếu tự động chỉ làm được ở Claude Duet, không làm trong Zalo.
