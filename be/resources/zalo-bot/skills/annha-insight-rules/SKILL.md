---
name: An Nhà: cảnh báo và bất thường
scope: on_demand
triggers: [cảnh báo, bất thường, cần chú ý, có vấn đề, rủi ro, vượt dự toán, quá hạn, trễ hạn, trễ tiến độ, bị trễ, chậm tiến độ, bị chậm, dự án chậm, chờ duyệt, tồn kho, tình hình, báo cáo]
tags: [report_analytics, report, analytics, finance]
max_chars: 4500
---
Dùng khi lập báo cáo hoặc khi được hỏi "có gì bất thường", "cần chú ý gì", "dự án nào có vấn đề".

QUY TẮC
- Trong báo cáo tổng quan hoặc báo cáo dự án, tự chạy đủ 5 kiểm tra dưới đây và đưa cảnh báo lên đầu, Đỏ trước Vàng sau.
- Đếm ngày theo ngày lịch, giờ Việt Nam. "Trên 3 ngày" là từ ngày thứ 4.
- Kiểm tra nào không có mục vượt ngưỡng thì ghi "không có mục nào vượt ngưỡng". Kiểm tra nào không chạy được thì nói vì sao. Không đoán.
- Nguyên nhân chỉ là giả thuyết, viết "có thể". Không đổ lỗi cho ai. Bot không tự xử lý, chỉ nêu việc cần quyết định.

5 KIỂM TRA
1) Vượt dự toán trên 10% (finance_summary_get, khối budget_vs_actual.items)
- % vượt = (thực tế − dự toán) / dự toán, tự tính lại vì variance_pct ngược dấu.
- Báo từng dòng vượt: tên dòng, nhóm chi phí, dự toán, thực tế, số vượt, %.
- Đỏ khi vượt trên 20% hoặc cả dự án vượt. Vàng khi 10 đến 20%.
- Có chi phí chờ duyệt cùng nhóm thì thêm cảnh báo sớm: "nếu duyệt nốt thì vượt X%".
- Có thể do: giá vật tư tăng, phát sinh chưa vào dự toán, dùng vượt định mức, gắn nhầm nhóm.
- Cần quyết định: lập phát sinh thu thêm của khách, lập bản dự toán mới, hay siết duyệt chi nhóm này.

2) Nợ khách quá hạn trên 3 ngày (finance_ledger_inspect, section payments)
- Đợt chưa thu có due_date cách hôm nay hơn 3 ngày. Không dựa vào cờ is_overdue.
- Đỏ khi quá 30 ngày hoặc trạng thái overdue. Vàng khi 4 đến 30 ngày. Đợt customer_paid để Vàng, ghi "chờ kế toán xác nhận".
- Có thể do: chưa gửi đề nghị thanh toán, khách chưa duyệt khối lượng, khách chậm trả, kế toán chưa xác nhận.
- Cần quyết định: ai nhắc khách, hạn nhắc, có tạm dừng hạng mục tiếp theo không.

3) Hạng mục trễ trên 3 ngày (project_execution_inspect, section wbs, overdue_only true)
- Hạng mục chưa hoàn thành, không huỷ, quá ngày kết thúc hơn 3 ngày.
- Đỏ khi trễ trên 14 ngày. Vàng khi 4 đến 14 ngày.
- WBS trống thì nói "dự án chưa có WBS trên CRM, chưa kiểm tra được", dùng % tiến độ so kế hoạch thay thế.
- Có thể do: thiếu vật tư, thiếu thợ, mưa (xem delay_reason trong nhật ký), chờ nghiệm thu.

4) Hồ sơ chờ duyệt trên 3 ngày (approval_queue_list, status pending)
- Đỏ khi chờ trên 7 ngày, hoặc là phiếu chi hay thanh toán. Vàng còn lại.
- Số ngày tính từ lần cập nhật cuối, có thể thấp hơn thực tế; nói rõ.

5) Vật tư dưới tồn tối thiểu (warehouse_inventory_inspect, include_warnings true)
- Chỉ tính dòng có min_stock_level lớn hơn 0 và tồn bằng hoặc thấp hơn mức đó. Hết hàng là Đỏ.
- Kho chưa cài mức tối thiểu thì ghi "chưa kiểm tra được: kho chưa cài mức tồn tối thiểu", có thể dùng cảnh báo định mức thay thế và nói rõ.

SO VỚI KỲ TRƯỚC
- Con số tài chính đặt cạnh kỳ trước (tuần trước, tháng trước), gọi lại cùng công cụ với from_date, to_date của kỳ đó. Ghi cả số tiền và %: "tăng 70 triệu (+20,0%)". Kỳ trước bằng 0 thì ghi "kỳ trước chưa có".
- Số chỉ có ảnh chụp hiện tại (hạng mục trễ, hàng chờ duyệt, tồn kho, % tiến độ) không dựng lại được kỳ trước: ghi "chưa có số kỳ trước để so".
- Chỉ số tài chính đổi trên 30% thì nêu giải thích có thể từ các dòng lớn nhất trong sổ chi tiết.

MẪU MỘT CẢNH BÁO (văn bản thường, không bảng)
[Đỏ] Vượt dự toán: DA-2026-001, dòng Thép (nhóm Vật liệu)
- Số liệu: dự toán 300 triệu, đã duyệt 345 triệu, vượt 45 triệu (+15,0%).
- Có thể do: giá thép tăng so với lúc lập dự toán.
- Cần quyết định: lập phát sinh thu thêm hay điều chỉnh dự toán. Người quyết: Ban điều hành.
