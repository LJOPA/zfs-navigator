<?php
// ZFS Navigator: the bottom of every page: the footer line, the sort/filter script and fold().
if (!defined('ZFSNAV')) { http_response_code(404); exit; }   // an include, not a page
?>
<hr>
<address>Generated <?= date('D M j H:i:s Y') ?> by <?= h($host) ?></address>
</td></tr></table>
</td></tr></table>

<script type="text/javascript">
<!--
// Click a header to sort; type to filter. Old-style JavaScript (ES3, DOM level 1)
// so it runs in old browsers too: no arrows, let/const, forEach, closest or dataset.
// Fold the sidebar away (close) or bring it back without reloading, and remember it in the
// zfssidebar cookie as ?sidebar= would. Returns false so the link isn't followed.
function fold(close) {
  var ids = ['side', 'band', 'strip', 'fold-show'], i, el;
  for (i = 0; i < ids.length; i++) {
    el = document.getElementById(ids[i]);
    if (!el || !el.style) return true;           // can't: follow the link instead
  }
  for (i = 0; i < ids.length; i++)
    document.getElementById(ids[i]).style.display = (i < 2) == close ? 'none' : '';
  var until = new Date();
  until.setTime(until.getTime() + 10 * 365 * 86400000);
  document.cookie = 'zfssidebar=' + (close ? 'closed' : 'open') + '; expires=' + until.toUTCString()
    + '; path=<?= h(cookiePath()) ?>; SameSite=Lax';
  if (window.fitCharts) fitCharts();             // the health page's charts have more or less room now
  return false;
}

function cellText(el) { return typeof el.textContent == 'string' ? el.textContent : el.innerText; }

// Shade the visible rows alternately again, as shade() does in PHP.
function stripe(tb) {
  var j, n = 0;
  for (j = 0; j < tb.rows.length; j++)
    if (tb.rows[j].style.display != 'none')
      tb.rows[j].setAttribute('bgcolor', n++ % 2 ? '#e0ffff' : '#ffffff');
}

function sortKey(row, i, num) {
  var c = row.cells[i], k = c.getAttribute('data-k');
  if (k === null || k === '') k = cellText(c);
  return num ? (parseFloat(k) || 0) : k.toLowerCase();
}

function sortBy(th) {
  var table = th.parentNode;
  while (table.tagName.toUpperCase() != 'TABLE') table = table.parentNode;
  var tb = table.tBodies[0], i = th.cellIndex, num = th.getAttribute('data-sort') == 'n';
  var dir = th.getAttribute('data-dir') == 'asc' ? -1 : 1;
  var cells = th.parentNode.cells, j, rows = [];
  for (j = 0; j < cells.length; j++) {
    cells[j].removeAttribute('data-dir');
    var last = cells[j].lastChild;
    if (last && last.className == 'arrow') cells[j].removeChild(last);
  }
  th.setAttribute('data-dir', dir > 0 ? 'asc' : 'desc');
  var arrow = document.createElement('span');
  arrow.className = 'arrow';
  arrow.appendChild(document.createTextNode(dir > 0 ? ' ^' : ' v'));
  th.appendChild(arrow);
  for (j = 0; j < tb.rows.length; j++) rows[rows.length] = tb.rows[j];
  rows.sort(function (a, b) {
    var x = sortKey(a, i, num), y = sortKey(b, i, num);
    return (x > y ? 1 : x < y ? -1 : 0) * dir;
  });
  for (j = 0; j < rows.length; j++) tb.appendChild(rows[j]);
  stripe(tb);
}

function filterRows(group, q) {
  var tables = document.getElementsByTagName('table'), t, j;
  q = q.toLowerCase();
  for (t = 0; t < tables.length; t++) {
    var g = tables[t].getAttribute('data-group') || tables[t].id;
    if (g != group || !tables[t].tBodies.length) continue;
    var rows = tables[t].tBodies[0].rows;
    for (j = 0; j < rows.length; j++)
      rows[j].style.display = q && cellText(rows[j]).toLowerCase().indexOf(q) < 0 ? 'none' : '';
    stripe(tables[t].tBodies[0]);
  }
}

(function () {
  var ths = document.getElementsByTagName('th'), ins = document.getElementsByTagName('input'), j;
  for (j = 0; j < ths.length; j++)
    if (ths[j].getAttribute('data-sort')) ths[j].onclick = function () { sortBy(this); };
  for (j = 0; j < ins.length; j++)
    if (ins[j].getAttribute('data-filter'))
      ins[j].onkeyup = function () { filterRows(this.getAttribute('data-filter'), this.value); };
})();
// -->
</script>
</body>
</html>
