/**
 * @file
 * The threshold-chart behaviour: one amount over time against a limit, the part
 * above the limit in the critical colour.
 *
 * Built exactly like flow-chart.src.js — a Drupal behaviour guarded by once,
 * colours read from the token custom properties, a MutationObserver re-reading
 * them when the mode changes, and a detach on `unload` that releases chart and
 * observer. Every word comes from the markup; this file holds none.
 */
import { Chart, layouts, LineController, LineElement, LinearScale, PointElement } from 'chart.js';

Chart.register(LinearScale, LineController, LineElement, PointElement);

const DAY = 864e5;

/**
 * Turns the recorded points into plot points, split where they cross the limit.
 *
 * @param {Array<{at: string, value: number}>} points
 *   The recorded points in time order.
 * @param {number} [limit]
 *   The limit; without one nothing is inserted.
 *
 * @return {Array<{x: number, y: number}>}
 *   The points in milliseconds and amount. A value equal to the limit is not
 *   over it, so a point on the limit needs no crossing of its own.
 */
export function splitAtLimit(points, limit) {
  const plot = [];
  points.forEach(({ at, value }) => {
    const next = { x: Date.parse(at), y: value };
    const last = plot.at(-1);
    if (last && (last.y - limit) * (next.y - limit) < 0) {
      plot.push({ x: last.x + ((next.x - last.x) * (limit - last.y)) / (next.y - last.y), y: limit });
    }
    plot.push(next);
  });
  return plot;
}

/**
 * Places the label of the last amount, in canvas pixels.
 *
 * @param {object} at
 *   The end of the recorded line `x` and `y`, the text's `width`, the plot's
 *   `plotLeft`, the limit's height `limitY` (NaN without a limit) and the
 *   right end of the limit's label `limitRight` (undefined without a label).
 *
 * @return {{left: number, bottom: number}}
 *   The text's left and bottom edge.
 */
export function endLabelPosition({ x, y, width, plotLeft, limitY, limitRight }) {
  const left = Math.max(x - width, plotLeft);
  // The label's box, 6 to 20 above the line's end, would hide the limit's line, 1.5 wide.
  const crosses = y - limitY > 5.25 && y - limitY < 20.75;
  // Each label's box reaches 2 beyond its text.
  if (left - 4 < limitRight && (crosses || Math.abs(y - limitY) < 16)) {
    // The limit's label has the place above its line: go on top of that label.
    return { left, bottom: limitY - 20 };
  }
  // shortcut: hides a recorded line that comes down from above the limit here, handle it when that shows up.
  return { left, bottom: (crosses ? limitY : y) - 6 };
}

/**
 * Reads every colour and font the canvas paints with.
 *
 * @param {Element} host
 *   The chart host element.
 *
 * @return {object}
 *   The resolved palette.
 */
function palette(host) {
  const style = getComputedStyle(host);
  const token = (name) => style.getPropertyValue(`--${name}`).trim();
  return {
    line: token('color-title'),
    over: token('color-state-unassigned'),
    overText: token('color-state-unassigned-ink'),
    grid: token('color-border'),
    text: token('color-text-light'),
    surface: token('color-surface'),
    family: style.fontFamily,
    medium: token('font-weight-medium'),
  };
}

Drupal.behaviors.bakersThresholdChart = {
  // Every live chart, keyed by the host that owns it; detach disposes of these.
  live: new Map(),

  attach(context) {
    once('bakers-threshold-chart', '[data-threshold-chart]', context).forEach((host) => {
      const canvas = host.querySelector('canvas');
      let model;
      try {
        model = JSON.parse(host.dataset.thresholdChart);
      } catch {
        return;
      }
      if (!canvas || !model.points?.length) {
        return;
      }
      const limit = model.limit?.value;
      const recorded = splitAtLimit(model.points, limit);
      const last = recorded.at(-1);
      const ticks = model.ticks ?? [];
      const dates = (model.dates ?? []).map(({ at, label }) => ({ value: Date.parse(at), label }));
      const times = [...recorded.map(({ x }) => x), ...dates.map(({ value }) => value)];
      const from = Math.min(...times);
      const to = Math.max(...times);
      // A single day still needs a width to sit in.
      const pad = from === to ? DAY : 0;
      const x = { min: from - pad, max: to + pad };
      // The colours are read while painting, so a mode change only repaints.
      let colours = palette(host);

      const datasets = [{
        data: recorded,
        borderWidth: 2,
        borderCapStyle: 'round',
        borderJoinStyle: 'round',
        borderColor: () => colours.line,
        backgroundColor: () => (last.y > limit ? colours.over : colours.line),
        // A line needs two points; a single one is drawn as a dot.
        pointRadius: recorded.length === 1 ? 3.5 : 0,
        pointBorderWidth: 0,
        segment: {
          borderColor: ({ p0, p1 }) => ((p0.parsed.y + p1.parsed.y) / 2 > limit ? colours.over : colours.line),
        },
      }];
      if (limit !== undefined) {
        datasets.push({
          data: [{ x: x.min, y: limit }, { x: x.max, y: limit }],
          borderWidth: 1.5,
          borderDash: [6, 4],
          borderColor: () => colours.line,
          pointRadius: 0,
        });
      }

      const setFont = (ctx) => {
        ctx.font = `${colours.medium} 12px ${colours.family}`;
      };
      const endLabelAt = ({ ctx, chartArea, scales }) => endLabelPosition({
        x: scales.x.getPixelForValue(last.x),
        y: scales.y.getPixelForValue(last.y),
        width: ctx.measureText(model.end_label).width,
        plotLeft: chartArea.left,
        limitY: scales.y.getPixelForValue(limit),
        limitRight: model.limit?.label ? chartArea.left + 4 + ctx.measureText(model.limit.label).width : undefined,
      });

      // Names the limit at its left end and the amount at the last point.
      const labels = {
        id: 'thresholdChartLabels',
        beforeLayout(chart) {
          // Room for a label above a line that ends at the top of the scale.
          chart.options.layout.padding = { top: 24 };
          if (!model.end_label) {
            return;
          }
          // A trial layout tells whether the end label goes on top of the limit's and needs more.
          layouts.update(chart, chart.width, chart.height);
          Object.values(chart.scales).forEach((scale) => scale.configure());
          const { ctx } = chart;
          ctx.save();
          setFont(ctx);
          if (endLabelAt(chart).bottom < 14) {
            chart.options.layout.padding = { top: 36 };
          }
          ctx.restore();
        },
        afterDatasetsDraw(chart) {
          const { ctx } = chart;
          ctx.save();
          setFont(ctx);
          ctx.textBaseline = 'bottom';
          // On the surface colour, so a grid line stops at the text.
          const write = (text, left, bottom) => {
            const ink = ctx.fillStyle;
            ctx.fillStyle = colours.surface;
            ctx.fillRect(left - 2, bottom - 14, ctx.measureText(text).width + 4, 14);
            ctx.fillStyle = ink;
            ctx.fillText(text, left, bottom);
          };
          if (model.limit?.label) {
            ctx.fillStyle = colours.line;
            write(model.limit.label, chart.chartArea.left + 4, chart.scales.y.getPixelForValue(limit) - 6);
          }
          if (model.end_label) {
            const { left, bottom } = endLabelAt(chart);
            ctx.fillStyle = last.y > limit ? colours.overText : colours.line;
            write(model.end_label, left, bottom);
          }
          ctx.restore();
        },
      };

      const axis = (marks) => ({
        border: { display: false },
        afterBuildTicks(scale) {
          scale.ticks = marks.map(({ value }) => ({ value }));
        },
        ticks: {
          color: () => colours.text,
          font: { family: colours.family, size: 12 },
          maxRotation: 0,
          callback: (value) => marks.find((mark) => mark.value === value)?.label ?? '',
        },
      });
      const xAxis = axis(dates);
      // On a narrow chart a date between the ends goes when it would touch its neighbour.
      const datesThatFit = (scale) => {
        const { ctx } = scale;
        ctx.save();
        ctx.font = `12px ${colours.family}`;
        const width = ({ label }) => ctx.measureText(label).width + 8;
        const position = ({ value }) => ((value - x.min) / (x.max - x.min)) * scale.maxWidth;
        const end = dates.length > 1 ? position(dates.at(-1)) - width(dates.at(-1)) : 0;
        let free = 0;
        scale.ticks = dates.filter((date, index) => {
          const isEnd = index === 0 || index === dates.length - 1;
          const left = index === 0 ? position(date) : position(date) - width(date) / 2;
          if (!isEnd && (left < free || left + width(date) > end)) {
            return false;
          }
          free = left + width(date);
          return true;
        }).map(({ value }) => ({ value }));
        ctx.restore();
      };
      const yAxis = axis(ticks);

      const chart = new Chart(canvas, {
        type: 'line',
        data: { datasets },
        options: {
          responsive: true,
          maintainAspectRatio: false,
          animation: false,
          events: [],
          // Other charts register these plugins on the shared Chart.
          plugins: { legend: { display: false }, tooltip: { enabled: false } },
          scales: {
            x: {
              ...xAxis,
              type: 'linear',
              ...x,
              afterBuildTicks: datesThatFit,
              grid: { display: false },
              ticks: { ...xAxis.ticks, align: 'inner', autoSkip: false },
            },
            y: {
              ...yAxis,
              min: 0,
              max: Math.max(...ticks.map(({ value }) => value), ...recorded.map(({ y }) => y), limit ?? 0),
              grid: { color: () => colours.grid, lineWidth: 1 },
              ticks: { ...yAxis.ticks, autoSkip: false },
            },
          },
        },
        plugins: [labels],
      });

      const observer = new MutationObserver(() => {
        colours = palette(host);
        chart.update('none');
      });
      observer.observe(document.documentElement, { attributes: true, attributeFilter: ['data-mode'] });
      this.live.set(host, { chart, observer });
    });
  },

  detach(context, settings, trigger) {
    // Only an unload actually removes the content.
    if (trigger !== 'unload') {
      return;
    }
    context.querySelectorAll('[data-threshold-chart]').forEach((host) => {
      const entry = this.live.get(host);
      if (!entry) {
        return;
      }
      entry.observer.disconnect();
      entry.chart.destroy();
      this.live.delete(host);
      once.remove('bakers-threshold-chart', host);
    });
  },
};
