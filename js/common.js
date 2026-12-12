// 세 화면이 함께 쓰는 작은 도우미. 글·이름 같은 사용자 입력은 항상 textContent로만 넣는다(innerHTML 사용 금지).
(function () {
  // h('div', {class: 'a', onclick: fn}, '글자', childNode) → 요소 만들기
  function h(tag, attrs) {
    var el = document.createElement(tag);
    Object.keys(attrs || {}).forEach(function (k) {
      var v = attrs[k];
      if (v === null || v === undefined || v === false) return;
      if (k === 'class') el.className = v;
      else if (k.slice(0, 2) === 'on') el.addEventListener(k.slice(2), v);
      else el.setAttribute(k, v === true ? '' : v);
    });
    Array.prototype.slice.call(arguments, 2).forEach(function add(c) {
      if (c === null || c === undefined || c === false) return;
      if (Array.isArray(c)) return c.forEach(add);
      el.appendChild(c.nodeType ? c : document.createTextNode(String(c)));
    });
    return el;
  }

  // 서버 호출. 성공하면 JSON을, 실패하면 화면에 보여줄 메시지가 담긴 Error를 던진다.
  function api(url, body) {
    var opts = { credentials: 'same-origin', headers: {} };
    if (body !== undefined) {
      opts.method = 'POST';
      opts.headers['Content-Type'] = 'application/json';
      opts.body = JSON.stringify(body);
    }
    return fetch(url, opts).then(function (res) {
      return res.json().catch(function () { return null; }).then(function (data) {
        if (!res.ok || !data || data.ok === false) {
          var err = new Error((data && data.error) || '서버와 연결하지 못했어요. 잠시 뒤에 다시 해 주세요.');
          err.status = res.status;
          throw err;
        }
        return data;
      });
    }, function () {
      throw new Error('인터넷 연결을 확인해 주세요.');
    });
  }

  function fmtTime(iso) {
    if (!iso) return '';
    return new Date(iso).toLocaleString('ko-KR', {
      timeZone: 'Asia/Seoul', year: 'numeric', month: 'long', day: 'numeric', hour: '2-digit', minute: '2-digit'
    });
  }

  // 'YYYY-MM-DD' 문자열을 하루씩 더하는 데 쓴다 (시간대 영향 없이).
  function addDays(ymd, n) {
    var p = ymd.split('-').map(Number);
    var d = new Date(Date.UTC(p[0], p[1] - 1, p[2] + n));
    return d.toISOString().slice(0, 10);
  }

  window.HH = { h: h, api: api, fmtTime: fmtTime, addDays: addDays };
})();
