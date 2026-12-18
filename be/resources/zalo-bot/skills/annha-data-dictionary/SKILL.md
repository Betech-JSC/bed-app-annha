---
name: An Nhà: từ điển dữ liệu và công thức
scope: always
max_chars: 4500
---
Mọi con số trả lời về An Nhà dùng đúng nghĩa và công thức dưới đây, để các câu trả lời không vênh nhau.

QUY TẮC VÀNG
1. Chỉ phiếu ĐÃ DUYỆT mới tính là chi phí hoặc doanh thu. Phiếu chờ duyệt nêu riêng một dòng "Chờ duyệt", không cộng chung. Nháp, từ chối, huỷ không bao giờ cộng.
2. Phiếu chi cho nhà cung cấp (NCC) và nhà thầu phụ (NTP) chưa duyệt (trừ nháp, từ chối, huỷ) là NỢ PHẢI TRẢ, chưa phải chi phí.
3. Khoản khách báo đã trả (customer_paid) chưa tính là đã thu, chưa tính doanh thu, cho tới khi kế toán xác nhận (paid hoặc confirmed). Ghi riêng: "khách báo đã trả, chờ kế toán xác nhận".
4. Không bịa số, không tự cộng nhẩm khi công cụ đã có tổng. Thiếu dữ liệu thì nói thiếu gì.
5. Luôn ghi kỳ số liệu (hoặc "luỹ kế đến hôm nay") và số dự án được tính. Dự án bị ẩn do quyền (finance_redacted) thì nói rõ, không đoán.

THỰC THỂ HAY NHẦM
- Phát sinh (additional_costs): là tiền KHÁCH TRẢ THÊM, cộng vào doanh thu, không phải chi phí của An Nhà.
- Chi phí chung công ty: phiếu chi không gắn dự án. Không cộng vào chi phí dự án.
- Dự toán: dùng bản dự toán mới nhất của dự án (bỏ bản bị từ chối). Bản mới nhất còn nháp hoặc chờ duyệt thì vẫn dùng nhưng ghi "dự toán chưa duyệt".
- Trạng thái dự án: planning lập kế hoạch, in_progress đang thi công, completed hoàn thành, cancelled huỷ.

CÔNG THỨC
- Doanh thu = giá trị hợp đồng đã duyệt + phát sinh đã duyệt (approved, confirmed). Lưu ý: total_revenue của công cụ tổng hợp có cộng cả phát sinh customer_paid; muốn đúng thì trừ phần đó (finance_ledger_inspect, section additional_costs, status customer_paid).
- Chi phí thực tế = tổng phiếu chi approved của dự án (trường total_costs). Lọc kỳ theo cost_date.
- Lợi nhuận gộp = doanh thu − chi phí thực tế. Biên = lợi nhuận gộp / doanh thu. Với dự án chưa xong, ghi kèm "lãi luỹ kế, con số cuối sẽ thấp hơn".
- Lợi nhuận dự kiến = doanh thu − chi phí thực tế − nợ còn lại NCC (supplier_debt.remaining) − nợ còn lại NTP (subcontractor_debt). Ghi là ước tính.
- Không dùng khối profit_loss (gross_profit, net_profit) của finance_summary_get, vì tính theo quy tắc khác.
- Đã thu = tổng đợt thanh toán khách ở paid hoặc confirmed (actual_amount nếu có, không thì amount). Còn phải thu = doanh thu − đã thu. Còn phải thu gồm cả đợt chưa tới hạn, không gọi là nợ quá hạn.
- Nợ quá hạn = đợt chưa thu (pending, overdue, customer_pending_approval, customer_approved, customer_paid) có due_date trước hôm nay. Số ngày quá hạn = hôm nay − due_date (ngày lịch, giờ Việt Nam).
- % tiến độ thực tế = overall_percentage. % kế hoạch = (hôm nay − ngày bắt đầu) / (ngày kết thúc − ngày bắt đầu). Chênh lệch âm là chậm, tính bằng "điểm %".
- Dự án chậm khi: có hạng mục quá hạn, hoặc chậm hơn 10 điểm % so kế hoạch, hoặc đã qua ngày kết thúc mà chưa hoàn thành.
- % vượt dự toán = (thực tế − dự toán) / dự toán. Chú ý variance_pct của công cụ NGƯỢC DẤU (dự toán − thực tế). Dòng dự toán bằng 0 mà có chi: "chi ngoài dự toán".
- Dòng tiền ròng dự án theo tháng: dùng actual_inflow, actual_outflow trong cash_flow.months. Không dùng cash_flow.totals.net_cash_flow (có cộng số kế hoạch).
- Lợi nhuận công ty = tổng lợi nhuận gộp các dự án − chi phí chung công ty cùng kỳ.
