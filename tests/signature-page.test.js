// Test cho trang docs/. Chạy: node --test tests/
const { test } = require('node:test');
const assert = require('node:assert');
const { createHash, createHmac } = require('node:crypto');
const { diagnose, forRequest, forCallback } = require('../docs/signature.js');

const SECRET = 'test-secret';
const BASE = { vnp_TxnRef: 'DH-1001', vnp_TmnCode: 'TESTCODE', vnp_OrderInfo: 'Thanh toan: 1001', vnp_Command: 'pay', vnp_Amount: '15000000' };

const hmac = (data, algorithm = 'sha512', secret = SECRET) => createHmac(algorithm, secret).update(data).digest('hex');
const sort = (params) => Object.fromEntries(Object.entries(params).sort(([a], [b]) => (a < b ? -1 : 1)));
const join = (params, encode = forRequest) => Object.entries(params).map(([k, v]) => `${encode(k)}=${encode(v)}`).join('&');
const url = (params, hash) => `https://shop.test/pay?${new URLSearchParams({ ...params, vnp_SecureHash: hash })}`;
const phpUrlencode = (text) => encodeURIComponent(text).replace(/%20/g, '+').replace(/[!'()*~]/g, (c) => '%' + c.charCodeAt(0).toString(16).toUpperCase());

const mistakes = {
    'không mã hóa': [{}, (p) => hmac(join(sort(p), String)), ['raw']],
    'encodeURIComponent': [{}, (p) => hmac(join(sort(p), encodeURIComponent)), ['space']],
    'quên sắp xếp': [{}, (p) => hmac(join(p)), ['order']],
    'hex chữ thường': [{}, (p) => hmac(join(sort(p)).replace(/%3A/g, '%3a')), ['lower']],
    'urlencode với dấu ngoặc': [{ vnp_OrderInfo: 'Don (VIP)' }, (p) => hmac(join(sort(p), phpUrlencode)), ['brackets']],
    'để nguyên dấu nháy': [{ vnp_OrderInfo: "Don 'VIP'" }, (p) => hmac(join(sort(p)).replace(/%27/g, "'")), ['quote']],
    'ký cả SecureHashType': [{ vnp_SecureHashType: 'HMACSHA512' }, (p) => hmac(join(sort(p))), ['type']],
    'ký cả tham số rỗng': [{ vnp_BankCode: '' }, (p) => hmac(join(sort(p))), ['empty']],
    'ký cả tham số lạ': [{ utm_source: 'zalo' }, (p) => hmac(join(sort(p))), ['foreign']],
    'SHA-256': [{}, (p) => hmac(join(sort(p)), 'sha256'), ['sha256']],
    'SHA-512 không HMAC': [{}, (p) => createHash('sha512').update(SECRET + join(sort(p))).digest('hex'), ['plain512']],
    'HashSecret thừa dấu cách': [{}, (p) => hmac(join(sort(p)), 'sha512', SECRET + ' '), ['secret']],
    'hai lỗi cùng lúc': [{ vnp_BankCode: '' }, (p) => hmac(join(p, String)), ['empty', 'order', 'raw']],
};

for (const [name, [extra, sign, expected]] of Object.entries(mistakes)) {
    test(`nhận ra: ${name}`, async () => {
        const params = { ...BASE, ...extra };
        const result = await diagnose(url(params, sign(params)), SECRET);

        assert.equal(result.status, 'found');
        assert.deepEqual([...result.issues].sort(), expected);
    });
}

test('chấp nhận chữ ký đúng ở cả hai chiều', async () => {
    const info = "Don (VIP)! *a* 'b' ~c";
    const request = { ...BASE, vnp_OrderInfo: info, vnp_BankCode: '' };
    const { vnp_Command, ...callback } = request;
    const signed = (params, encode) => hmac(join(sort(Object.fromEntries(Object.entries(params).filter(([, v]) => v !== ''))), encode));

    assert.equal(forRequest(info), 'Don+(VIP)!+*a*+%27b%27+%7Ec');
    assert.equal(forCallback(info), 'Don+%28VIP%29%21+*a*+%27b%27+%7Ec');
    assert.equal((await diagnose(url(request, signed(request, forRequest)), SECRET)).status, 'valid');
    assert.equal((await diagnose(url(callback, signed(callback, forCallback)), SECRET)).status, 'valid');
});

test('không đoán bừa khi sai khóa, và báo khi thiếu chữ ký', async () => {
    assert.equal((await diagnose(url(BASE, hmac(join(sort(BASE)), 'sha512', 'other')), SECRET)).status, 'unknown');
    assert.equal((await diagnose('https://shop.test/pay?vnp_Amount=1', SECRET)).status, 'missing');
    assert.equal((await diagnose('khong phai url %E0%A4%A', SECRET)).status, 'missing');
});
