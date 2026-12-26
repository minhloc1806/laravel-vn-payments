/*
 * Tìm lý do chữ ký VNPay sai. Chạy hoàn toàn trên máy người dùng, không gọi mạng.
 * Quy tắc mã hóa quan sát được trên sandbox VNPay ngày 26/12/2026.
 */
(function (root) {
    'use strict';

    const hex = (char) => '%' + char.charCodeAt(0).toString(16).toUpperCase();
    // encodeURIComponent để nguyên ! ' ( ) * ~, nên chỉ cần mã hóa thêm những ký tự được liệt kê.
    const encoder = (escape, space = '+') => (text) => encodeURIComponent(text).replace(/%20/g, space).replace(escape, hex);

    const forRequest = encoder(/['~]/g); //    để nguyên ! ( ) *
    const forCallback = encoder(/[!'()~]/g); // để nguyên *
    const lowerHex = (encode) => (text) => encode(text).replace(/%[0-9A-F]{2}/g, (code) => code.toLowerCase());

    const MESSAGES = {
        raw: ['Chưa mã hóa giá trị khi ký', 'Bạn ký chuỗi thô, còn VNPay ký chuỗi đã URL-encode. Hãy mã hóa cả tên và giá trị, rồi dùng đúng một chuỗi đó để ký và để ghép vào URL.'],
        space: ['Khoảng trắng thành %20', 'VNPay cần khoảng trắng thành dấu +. Lỗi này thường do rawurlencode() trong PHP, encodeURIComponent() trong JavaScript hoặc Uri.EscapeDataString() trong C#.'],
        brackets: ['Mã hóa cả các ký tự ! ( ) *', 'Trong URL thanh toán, VNPay để nguyên các ký tự này, còn urlencode() của PHP, URLEncoder của Java và URLSearchParams của JavaScript thì mã hóa. Cách đơn giản nhất là bỏ chúng khỏi nội dung đơn hàng.'],
        quote: ['Để nguyên dấu \' hoặc ~', 'VNPay mã hóa hai ký tự này thành %27 và %7E, còn encodeURIComponent() thì không. Cách đơn giản nhất là bỏ chúng khỏi nội dung đơn hàng.'],
        lower: ['Mã %XX viết bằng chữ thường', 'VNPay cần chữ hoa, ví dụ %3A thay vì %3a. Trong C#, hãy dùng WebUtility.UrlEncode() thay cho HttpUtility.UrlEncode().'],
        order: ['Chưa sắp xếp tham số', 'Hãy sắp xếp tham số theo tên từ A đến Z trước khi ký, ví dụ bằng ksort() trong PHP.'],
        type: ['Ký cả vnp_SecureHashType', 'Hãy bỏ vnp_SecureHashType cùng với vnp_SecureHash ra khỏi dữ liệu ký.'],
        empty: ['Ký cả tham số rỗng', 'VNPay bỏ qua tham số rỗng. Hãy bỏ chúng trước khi ký, thường gặp nhất là vnp_BankCode.'],
        foreign: ['Ký cả tham số không bắt đầu bằng vnp_', 'Chỉ các tham số bắt đầu bằng vnp_ được đưa vào dữ liệu ký.'],
        amount: ['Chia vnp_Amount cho 100 quá sớm', 'Hãy kiểm tra chữ ký trước, chia số tiền sau.'],
        sha256: ['Dùng SHA-256', 'Phiên bản 2.1.0 cần HMAC-SHA512.'],
        plain512: ['Dùng SHA-512 thường, không phải HMAC', 'Phiên bản 2.1.0 cần HMAC-SHA512, với HashSecret làm khóa.'],
        secret: ['HashSecret trong code có ký tự thừa', 'Chữ ký khớp khi thêm dấu cách, xuống dòng hoặc dấu nháy vào HashSecret. Hãy kiểm tra lại file .env hoặc file cấu hình.'],
    };

    const decode = (text) => {
        const spaced = text.replace(/\+/g, ' ');

        try {
            return decodeURIComponent(spaced);
        } catch {
            return spaced; // %XX hỏng: giữ nguyên để người dùng nhìn thấy
        }
    };

    /** Lấy tham số theo đúng thứ tự trong URL. Trùng tên thì lấy giá trị sau, giống PHP. */
    function parse(input) {
        let query = input.trim().replace(/[\r\n\t]+/g, '').replace(/^["'<]+|["'>]+$/g, '').replace(/&amp;/g, '&');
        const start = query.indexOf('?');
        query = (start === -1 ? query : query.slice(start + 1)).split('#')[0];
        const params = new Map();

        for (const pair of query.split('&')) {
            const at = pair.indexOf('=');
            if (pair !== '') params.set(decode(at === -1 ? pair : pair.slice(0, at)), at === -1 ? '' : decode(pair.slice(at + 1)));
        }

        return params;
    }

    const byName = ([a], [b]) => (a < b ? -1 : a > b ? 1 : 0);
    const join = (pairs, encode) => pairs.map(([name, value]) => `${encode(name)}=${encode(value)}`).join('&');
    const toHex = (buffer) => Array.from(new Uint8Array(buffer), (byte) => byte.toString(16).padStart(2, '0')).join('');
    const bytes = (text) => new TextEncoder().encode(text);

    async function hmac(algorithm, secret, data) {
        const key = await root.crypto.subtle.importKey('raw', bytes(secret), { name: 'HMAC', hash: algorithm }, false, ['sign']);

        return toHex(await root.crypto.subtle.sign('HMAC', key, bytes(data)));
    }

    const digest = async (algorithm, data) => toHex(await root.crypto.subtle.digest(algorithm, bytes(data)));

    /** Mọi chuỗi có thể đã được đem ký, chuỗi ít lỗi nhất đứng trước. */
    function candidates(params, isRequest) {
        const all = [...params].filter(([name]) => name !== 'vnp_SecureHash');
        const isType = ([name]) => name === 'vnp_SecureHashType';
        const isEmpty = ([, value]) => value === '';
        const isForeign = ([name]) => !name.startsWith('vnp_');
        const choices = (test) => (all.some(test) ? [false, true] : [false]);

        const encodings = [
            [[], isRequest ? forRequest : forCallback],
            [['raw'], (text) => text],
            [['space'], encoder(/[!'()*]/g, '%20')], // rawurlencode
            [['space'], encoder(/[]/g, '%20')], //     encodeURIComponent
            [['brackets'], encoder(/[!'()*~]/g)], //   urlencode
            [['brackets'], forCallback], //            URLEncoder, URLSearchParams
            [['quote'], encoder(/[]/g)], //            encodeURIComponent, đổi %20 thành +
            [['lower'], lowerHex(forRequest)], //      HttpUtility.UrlEncode
            [['lower'], lowerHex(encoder(/[!'()*~]/g))],
        ];
        const amount = params.get('vnp_Amount') ?? '';
        const found = new Map();

        for (const [encodingIssue, encode] of encodings)
            for (const unsorted of [false, true])
                for (const type of choices(isType))
                    for (const empty of choices(isEmpty))
                        for (const foreign of choices(isForeign))
                            for (const divided of /^\d+$/.test(amount) ? [false, true] : [false]) {
                                let pairs = all.filter((p) => (type || !isType(p)) && (empty || !isEmpty(p)) && (foreign || !isForeign(p)));
                                if (divided) pairs = pairs.map(([n, v]) => [n, n === 'vnp_Amount' ? v + '00' : v]);
                                if (!unsorted) pairs = [...pairs].sort(byName);

                                const data = join(pairs, encode);
                                const issues = [
                                    ...encodingIssue,
                                    ...(unsorted ? ['order'] : []),
                                    ...(type ? ['type'] : []),
                                    ...(empty && isRequest ? ['empty'] : []), // chiều về: code mẫu VNPay ký cả tham số rỗng
                                    ...(foreign ? ['foreign'] : []),
                                    ...(divided ? ['amount'] : []),
                                ];
                                const known = found.get(data);
                                if (!known || issues.length < known.length) found.set(data, issues);
                            }

        return [...found].map(([data, issues]) => ({ data, issues })).sort((a, b) => a.issues.length - b.issues.length);
    }

    /**
     * @returns {Promise<{status: 'valid'|'found'|'unknown'|'missing', direction: string, params: Map, issues: string[],
     *   signedData: ?string, correctData: string, correctHash: string, givenHash: string}>}
     */
    async function diagnose(input, secret) {
        const params = parse(input);
        const givenHash = (params.get('vnp_SecureHash') ?? '').trim().toLowerCase();
        // vnp_Command chỉ có trong URL gửi sang VNPay.
        const isRequest = params.has('vnp_Command');
        const list = candidates(params, isRequest);
        const correctData = join(
            [...params].filter(([n, v]) => n.startsWith('vnp_') && v !== '' && n !== 'vnp_SecureHash' && n !== 'vnp_SecureHashType').sort(byName),
            isRequest ? forRequest : forCallback,
        );
        const correctHash = await hmac('SHA-512', secret, correctData);
        const result = (status, issues = [], signedData = null) => ({
            status, issues, signedData, params, givenHash, correctData, correctHash, direction: isRequest ? 'request' : 'callback',
        });

        if (givenHash === '' || correctData === '') return result('missing');

        const tries = [
            [[], (data) => hmac('SHA-512', secret, data)],
            [['sha256'], (data) => hmac('SHA-256', secret, data)],
            [['plain512'], (data) => digest('SHA-512', secret + data)],
            [['sha256'], (data) => digest('SHA-256', secret + data)],
            ...[secret + ' ', ' ' + secret, secret + '\n', secret + '\r', secret + '\r\n', `"${secret}"`, `'${secret}'`]
                .map((wrong) => [['secret'], (data) => hmac('SHA-512', wrong, data)]),
        ];

        for (const [extra, hash] of tries)
            for (const { data, issues } of list)
                if ((await hash(data)) === givenHash) {
                    const total = [...issues, ...extra];

                    return result(total.length === 0 ? 'valid' : 'found', total, data);
                }

        return result('unknown');
    }

    const api = { diagnose, parse, forRequest, forCallback, MESSAGES };
    if (typeof module !== 'undefined' && module.exports) module.exports = api;
    else root.VnpaySignature = api;
})(globalThis);
