(function () {
    'use strict';

    const { diagnose, forRequest, MESSAGES } = VnpaySignature;
    const $ = (id) => document.getElementById(id);
    const [form, url, secret, toggle, box] = ['form', 'url', 'secret', 'toggle', 'result'].map($);

    // Dữ liệu người dùng chỉ được đưa vào trang dưới dạng chữ, không bao giờ dưới dạng HTML.
    const el = (tag, ...children) => {
        const node = document.createElement(tag);
        node.append(...children);

        return node;
    };

    /** Tô đậm đoạn khác nhau giữa hai chuỗi, tính từ hai đầu vào. */
    function difference(text, other) {
        let start = 0;
        while (start < text.length && text[start] === other[start]) start++;

        let end = 0;
        while (end < Math.min(text.length, other.length) - start && text.at(-1 - end) === other.at(-1 - end)) end++;

        const changed = text.slice(start, text.length - end);

        return el('pre', text.slice(0, start), ...(changed ? [el('mark', changed)] : []), text.slice(text.length - end));
    }

    function show(good, title, ...content) {
        box.className = good ? 'good' : '';
        box.replaceChildren(el('h2', title), ...content);
        box.hidden = false;
        box.scrollIntoView({ block: 'nearest' });
    }

    function render(r) {
        const correct = [el('h3', 'Chuỗi đúng để ký'), el('pre', r.correctData), el('h3', 'Chữ ký đúng'), el('pre', r.correctHash)];

        if (r.status === 'missing') {
            return show(false, 'Chưa đủ dữ liệu để kiểm tra',
                el('p', r.givenHash === '' ? 'Không thấy vnp_SecureHash. Hãy dán cả URL, tính từ https:// đến hết.' : 'Không thấy tham số nào bắt đầu bằng vnp_.'));
        }

        if (r.status === 'valid') {
            return show(true, 'Chữ ký hợp lệ',
                el('p', r.direction === 'request'
                    ? 'URL này được ký đúng. Nếu VNPay vẫn từ chối, hãy xem mã lỗi: 72 là sai vnp_TmnCode, 15 là sai giờ hoặc link đã hết hạn.'
                    : 'Dữ liệu VNPay gửi về là thật và chưa bị sửa. Nếu code của bạn vẫn báo sai, hãy so chuỗi đem ký với chuỗi dưới đây.'),
                ...correct);
        }

        if (r.status === 'found') {
            const list = el('ul', ...[...new Set(r.issues)].map((issue) => {
                const [name, fix] = MESSAGES[issue];

                return el('li', el('strong', name + '. '), fix);
            }));
            const data = r.signedData === r.correctData ? [] : [el('h3', 'Chuỗi bạn đã ký'), difference(r.signedData, r.correctData)];

            return show(false, list.children.length === 1 ? 'Đã tìm ra lỗi' : `Đã tìm ra ${list.children.length} lỗi`, list, ...data,
                el('h3', 'Chuỗi đúng để ký'), difference(r.correctData, r.signedData), el('h3', 'Chữ ký đúng'), el('pre', r.correctHash));
        }

        const checks = [
            'HashSecret có đúng với vnp_TmnCode ' + (r.params.get('vnp_TmnCode') || '(không có trong URL)') + ' không? Mỗi mã có một HashSecret riêng.',
            'Có lẫn khóa sandbox với khóa thật không?',
            'URL có bị sửa hoặc cắt bớt sau khi ký không?',
        ];
        if (r.givenHash.length !== 128) checks.unshift(`vnp_SecureHash dài ${r.givenHash.length} ký tự, trong khi HMAC-SHA512 luôn dài 128. Chữ ký bị cắt hoặc dùng thuật toán khác.`);

        show(false, 'Không khớp lỗi thường gặp nào', el('p', 'Nhiều khả năng HashSecret không đúng. Hãy kiểm tra:'), el('ul', ...checks.map((c) => el('li', c))), ...correct);
    }

    form.addEventListener('submit', async (event) => {
        event.preventDefault();

        try {
            render(await diagnose(url.value, secret.value.trim()));
        } catch (error) {
            show(false, 'Trình duyệt không tính được chữ ký', el('p', 'Hãy mở trang bằng địa chỉ https:// và dùng trình duyệt mới. Chi tiết: ' + error.message));
        }
    });

    toggle.addEventListener('click', () => {
        const visible = secret.type === 'password';
        secret.type = visible ? 'text' : 'password';
        toggle.textContent = visible ? 'Ẩn' : 'Hiện';
        toggle.setAttribute('aria-pressed', String(visible));
    });

    $('sample').addEventListener('click', () => {
        // Khóa giả. Chữ ký này được tính trên chuỗi chưa mã hóa.
        const params = { vnp_Amount: '15000000', vnp_Command: 'pay', vnp_CreateDate: '20261226120000', vnp_CurrCode: 'VND', vnp_IpAddr: '127.0.0.1', vnp_Locale: 'vn', vnp_OrderInfo: 'Thanh toan don hang 1001', vnp_OrderType: 'other', vnp_ReturnUrl: 'https://shop.test/vnpay/return', vnp_TmnCode: 'DEMO0001', vnp_TxnRef: 'DH1001', vnp_Version: '2.1.0' };
        const query = Object.entries(params).map(([name, value]) => `${name}=${forRequest(value)}`).join('&');
        url.value = `https://sandbox.vnpayment.vn/paymentv2/vpcpay.html?${query}&vnp_SecureHash=4f78780d5f0add80ec3d1319f2dab6d9d19524bb77c2c94cdc5b45efbe1a4a5ae3e7b140c74a1ec5ed2c1d74dad1acbdea2888f7428a3108777f49a8baaef7a1`;
        secret.value = 'KHOA-GIA-DE-THU';
        form.requestSubmit();
    });
})();
