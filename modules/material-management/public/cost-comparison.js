/*
 * 清单成本对比：图例开关 + 柱状图重排（2026-12-23）
 *
 * 点图例把那个系列从图里划掉（再点一次恢复）：只切前端显示，不重新查数、不动数据。
 * 状态写在按钮的 aria-pressed 和图表根的 data-off 上，隐藏交给 CSS。
 * 关掉之后不是留一块空白：按「图上还剩几个可见系列」重算行高、行位移、整图高度和网格线终点，
 * 少一个系列行就变矮、每个系列在行内重新居中，整张图跟着收缩。
 */
(function () {
    'use strict';

    var known = ['boq', 'measured', 'actual', 'income'];

    function chartIn(legend) {
        var panel = legend.closest('[data-cmp-panel]');

        return panel ? panel.querySelector('[data-cmp-chart]') : null;
    }

    function round(value) {
        return Math.round(value * 10) / 10;
    }

    function thousand(value) {
        return Math.round(value).toString().replace(/\B(?=(\d{3})+(?!\d))/g, ',');
    }

    // 轴标签口径跟服务端一致：
    // - yuan：总表第三节，一万以上折万元、不足一万给元；
    // - plain：单专业页，一万以上折万元（2 位）、不足一万给纯数字；
    // - wan1 / yuan1：第一二节按最大值锁一个单位，整根轴不混排。
    function axisText(value, mode) {
        if (mode === 'wan1' || mode === 'yuan1') {
            if (!(value > 0)) {
                return mode === 'wan1' ? '0' : '0 元';
            }
            if (mode === 'wan1') {
                return (value / 10000).toFixed(1) + ' 万';
            }

            return thousand(value) + ' 元';
        }
        if (!(value > 0)) {
            return mode === 'yuan' ? '0 元' : '0';
        }
        if (value >= 10000) {
            return (value / 10000).toFixed(mode === 'yuan' ? 1 : 2) + ' 万';
        }

        return mode === 'yuan' ? thousand(value) + ' 元' : thousand(value);
    }

    // 比例尺只认「图上还开着的系列」：关掉最大的那个，剩下的柱跟着拉长，刻度一起换算。
    function rescale(svg, data, active) {
        var areaW = data.areaW || 0;
        if (!areaW) {
            return;
        }

        var groups = svg.querySelectorAll('[data-series][data-v]');
        var max = 0;
        var i;

        for (i = 0; i < groups.length; i += 1) {
            if (active.indexOf(groups[i].getAttribute('data-series')) === -1) {
                continue;
            }
            var value = parseFloat(groups[i].getAttribute('data-v'));
            if (value > max) {
                max = value;
            }
        }
        if (!(max > 0)) {
            max = data.max || 0;
        }
        if (!(max > 0)) {
            return;
        }

        for (i = 0; i < groups.length; i += 1) {
            var group = groups[i];
            var rect = group.querySelector('rect');
            if (!rect) {
                continue;
            }
            var barValue = parseFloat(group.getAttribute('data-v'));
            var width = barValue > 0 ? Math.min(areaW, Math.max(2, barValue / max * areaW)) : 0;
            rect.setAttribute('width', round(width));

            var text = group.querySelector('.cmp-value');
            if (!text) {
                continue;
            }
            var inside = typeof data.insideAt === 'number' && width > data.insideAt;
            text.setAttribute('x', round(inside ? data.labelW + width - data.insideGap : data.labelW + width + data.valueGap));
            text.setAttribute('text-anchor', inside ? 'end' : 'start');
            if (inside) {
                text.classList.add('cmp-value--in');
            } else {
                text.classList.remove('cmp-value--in');
            }
        }

        var ticks = svg.querySelectorAll('.cmp-axis[data-tick]');
        for (i = 0; i < ticks.length; i += 1) {
            ticks[i].textContent = axisText(max * parseFloat(ticks[i].getAttribute('data-tick')), data.tickMode);
        }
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

    function layoutOf(chart) {
        var svg = chart.querySelector('svg');
        if (!svg) {
            return null;
        }
        // 参数可能挂在图表根 div 上，也可能挂在 svg 上，两处都认。
        var raw = chart.getAttribute('data-cmp-layout') || svg.getAttribute('data-cmp-layout');
        if (!raw) {
            return null;
        }

        try {
            return { svg: svg, data: JSON.parse(raw) };
        } catch (error) {
            return null;
        }
    }

    // 图上真正能画的系列（有分组、又没被图例关掉），顺序固定，避免每次点击槽位乱跳。
    function activeSeries(chart) {
        var off = (chart.getAttribute('data-off') || '').split(/\s+/).filter(function (token) {
            return token !== '';
        });

        return known.filter(function (series) {
            return off.indexOf(series) === -1 && chart.querySelector('[data-series="' + series + '"]');
        });
    }

    function reflow(chart) {
        var layout = layoutOf(chart);
        if (!layout) {
            return;
        }

        var svg = layout.svg;
        var data = layout.data;
        var active = activeSeries(chart);
        var count = Math.max(1, active.length);
        // 行高下限：标签有字高，不能只按柱数无限压扁
        var rowH = Math.max(data.minRowH || 0, data.barTop * 2 + count * data.barH + (count - 1) * data.gap);
        var rows = svg.querySelectorAll('.cmp-row');
        var viewBox = (svg.getAttribute('viewBox') || '').split(/[\s,]+/);
        var index;
        var i;

        for (index = 0; index < rows.length; index += 1) {
            var row = rows[index];
            var top = data.topAxis + index * rowH;
            row.setAttribute('transform', 'translate(0 ' + round(top) + ')');

            var label = row.querySelector('.cmp-label');
            if (label) {
                label.setAttribute('y', round(rowH / 2 + data.labelDy));
            }

            // 标签做成链接时带一块透明命中区，行高变了要跟着挪，否则点不中的地方会错位
            var hit = row.querySelector('.cmp-label-hit');
            if (hit) {
                hit.setAttribute('y', round(rowH / 2 + data.labelDy - 13));
            }

            // 链接标签下面的那条线同理，跟着基线一起挪
            var rule = row.querySelector('.cmp-label-rule');
            if (rule) {
                var ruleY = round(rowH / 2 + data.labelDy + 3.5);
                rule.setAttribute('y1', ruleY);
                rule.setAttribute('y2', ruleY);
            }

            var groups = Array.prototype.filter.call(row.querySelectorAll('[data-series]'), function (group) {
                return active.indexOf(group.getAttribute('data-series')) !== -1;
            });
            // 每行只排可见系列，从行顶第一个槽位往下紧排：关了某系列不留空白，同一系列也不会上下错位。
            for (i = 0; i < groups.length; i += 1) {
                groups[i].setAttribute('transform', 'translate(0 ' + round(data.barTop + i * (data.barH + data.gap)) + ')');
            }
        }

        var chartH = data.topAxis + rows.length * rowH + data.bottomPad;
        svg.setAttribute('viewBox', '0 0 ' + viewBox[2] + ' ' + round(chartH));

        var grids = svg.querySelectorAll('line.cmp-grid');
        for (i = 0; i < grids.length; i += 1) {
            grids[i].setAttribute('y1', round(data.topAxis - data.gridTop));
            grids[i].setAttribute('y2', round(chartH - data.gridBottom));
        }

        rescale(svg, data, active);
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
        reflow(chart);
    });

    // 首屏按真实几何归位一次：服务端算的行高与这里同一套公式，正常情况下像素不动。
    function init() {
        var charts = document.querySelectorAll('[data-cmp-chart]');
        var i;
        for (i = 0; i < charts.length; i += 1) {
            reflow(charts[i]);
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
