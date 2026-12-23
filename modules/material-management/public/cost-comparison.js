/*
 * 清单成本对比：图例开关（2026-12-23）
 *
 * 点图例把那个系列从图里划掉（再点一次恢复）：只切前端显示，不重新查数、不动数据。
 * 状态写在按钮的 aria-pressed 和图表根的 data-off 上，隐藏交给 CSS，
 * 所以「关掉」这件事在有无 JS 时都只影响这一张图。
 */
(function () {
    'use strict';

    var known = ['boq', 'measured', 'actual', 'income'];

    function chartIn(legend) {
        var panel = legend.closest('[data-cmp-panel]');

        return panel ? panel.querySelector('[data-cmp-chart]') : null;
    }

    function setOff(chart, series, off) {
        var current = (chart.getAttribute('data-off') || '').split(/\s+/).filter(function (token) {
            return token !== '';
        });
        var index = current.indexOf(series);

        if (off && index === -1) {
            current.push(series);
        } else if (!off && index !== -1) {
            current.splice(index, 1);
        }

        if (current.length === 0) {
            chart.removeAttribute('data-off');
        } else {
            chart.setAttribute('data-off', current.join(' '));
        }
    }

    document.addEventListener('click', function (event) {
        var button = event.target.closest ? event.target.closest('[data-cmp-legend] [data-series]') : null;
        if (!button) {
            return;
        }

        var series = button.getAttribute('data-series');
        var chart = chartIn(button);
        if (known.indexOf(series) === -1 || !chart) {
            return;
        }

        event.preventDefault();
        var shown = button.getAttribute('aria-pressed') !== 'false';
        button.setAttribute('aria-pressed', shown ? 'false' : 'true');
        setOff(chart, series, shown);
    });
})();
