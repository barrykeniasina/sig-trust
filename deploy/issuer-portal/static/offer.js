(function () {
  var tx = document.getElementById('tx');
  var reveal = document.getElementById('reveal');
  reveal.addEventListener('click', function () {
    var hidden = tx.classList.toggle('hidden-code');
    tx.textContent = hidden ? '••••••' : tx.dataset.code;
    reveal.textContent = hidden ? 'Show' : 'Hide';
  });
  var countdown = document.getElementById('countdown');
  var expires = Number(countdown.dataset.expires) * 1000;
  function tick() {
    var left = Math.max(0, Math.round((expires - Date.now()) / 1000));
    if (left === 0) {
      countdown.textContent = 'Expired — create a new offer.';
      countdown.classList.add('expired');
      document.getElementById('qr').classList.add('expired');
      return;
    }
    countdown.textContent = 'Expires in ' + Math.floor(left / 60) + ':' + String(left % 60).padStart(2, '0');
    setTimeout(tick, 1000);
  }
  tick();
})();
