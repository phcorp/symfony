import { spawn } from 'node:child_process';
import { createHash } from 'node:crypto';
import { mkdtemp, readFile, writeFile, mkdir, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { dirname, resolve, join } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const directory = resolve(dirname(fileURLToPath(import.meta.url)), '../Fixtures/BrowserReference');
const settings = JSON.parse(await readFile(join(directory, 'profiles.json'), 'utf8'));
const selectArgument = process.argv.slice(2).find(argument => argument.startsWith('--select-markup-cases='));
const selectPath = selectArgument ? resolve(selectArgument.slice('--select-markup-cases='.length)) : null;
const containmentArgument = process.argv.slice(2).find(argument => argument.startsWith('--paint-containment-cases='));
const containmentPath = containmentArgument ? resolve(containmentArgument.slice('--paint-containment-cases='.length)) : null;
const borderArgument = process.argv.slice(2).find(argument => argument.startsWith('--border-cases='));
const borderPath = borderArgument ? resolve(borderArgument.slice('--border-cases='.length)) : null;
const inlineDecorationArgument = process.argv.slice(2).find(argument => argument.startsWith('--inline-decoration-cases='));
const inlineDecorationPath = inlineDecorationArgument ? resolve(inlineDecorationArgument.slice('--inline-decoration-cases='.length)) : null;
const inlineAlignmentArgument = process.argv.slice(2).find(argument => argument.startsWith('--inline-alignment-cases='));
const inlineAlignmentPath = inlineAlignmentArgument ? resolve(inlineAlignmentArgument.slice('--inline-alignment-cases='.length)) : null;
const gridArgument = process.argv.slice(2).find(argument => argument.startsWith('--grid-cases='));
const gridPath = gridArgument ? resolve(gridArgument.slice('--grid-cases='.length)) : null;
const markerArgument = process.argv.slice(2).find(argument => argument.startsWith('--marker-cases='));
const markerPath = markerArgument ? resolve(markerArgument.slice('--marker-cases='.length)) : null;
const marqueeArgument = process.argv.slice(2).find(argument => argument.startsWith('--marquee-cases='));
const marqueePath = marqueeArgument ? resolve(marqueeArgument.slice('--marquee-cases='.length)) : null;
const floatArgument = process.argv.slice(2).find(argument => argument.startsWith('--float-cases='));
const floatPath = floatArgument ? resolve(floatArgument.slice('--float-cases='.length)) : null;
const caretArgument = process.argv.slice(2).find(argument => argument.startsWith('--caret-context-cases='));
const caretPath = caretArgument ? resolve(caretArgument.slice('--caret-context-cases='.length)) : null;
const inputArgument = process.argv.slice(2).find(argument => argument.startsWith('--input-selection-cases='));
const inputPath = inputArgument ? resolve(inputArgument.slice('--input-selection-cases='.length)) : null;
const commandArgument = process.argv.slice(2).find(argument => argument.startsWith('--command-cases='));
const commandPath = commandArgument ? resolve(commandArgument.slice('--command-cases='.length)) : null;
const mediaArgument = process.argv.slice(2).find(argument => argument.startsWith('--media-cases='));
const mediaPath = mediaArgument ? resolve(mediaArgument.slice('--media-cases='.length)) : null;
const initialArgument = process.argv.slice(2).find(argument => argument.startsWith('--initial-letter-cases='));
const initialPath = initialArgument ? resolve(initialArgument.slice('--initial-letter-cases='.length)) : null;
const columnArgument = process.argv.slice(2).find(argument => argument.startsWith('--column-cases='));
const columnPath = columnArgument ? resolve(columnArgument.slice('--column-cases='.length)) : null;
const geometryArgument = process.argv.slice(2).find(argument => argument.startsWith('--geometry-cases='));
const geometryPath = geometryArgument ? resolve(geometryArgument.slice('--geometry-cases='.length)) : null;
// Scenes recorded again among the geometry cases, the others kept: all of them without one
const sceneArguments = process.argv.slice(2).filter(argument => argument.startsWith('--scene='));
const geometryScenes = sceneArguments.map(argument => argument.slice('--scene='.length));
if (geometryScenes.length && !geometryPath) throw new Error('Scenes are selected among the geometry cases only.');
const animationArgument = process.argv.slice(2).find(argument => argument.startsWith('--animation-cases='));
const animationPath = animationArgument ? resolve(animationArgument.slice('--animation-cases='.length)) : null;
if ([inlineDecorationPath, inlineAlignmentPath, selectPath, containmentPath, borderPath, gridPath, markerPath, marqueePath, floatPath, initialPath, mediaPath, commandPath, inputPath, caretPath, columnPath, geometryPath, animationPath].filter(Boolean).length > 1) throw new Error('Layout fixture sets must be regenerated separately.');
const requestedFixtures = process.argv.slice(2).filter(argument => argument !== inlineDecorationArgument && argument !== inlineAlignmentArgument && argument !== selectArgument && argument !== containmentArgument && argument !== borderArgument && argument !== gridArgument && argument !== markerArgument && argument !== marqueeArgument && argument !== floatArgument && argument !== initialArgument && argument !== mediaArgument && argument !== commandArgument && argument !== inputArgument && argument !== caretArgument && argument !== columnArgument && argument !== geometryArgument && !sceneArguments.includes(argument) && argument !== animationArgument).map(argument => argument.replace(/^--fixture=/, ''));
if (requestedFixtures.some(fixture => !settings.fixtures.includes(fixture))) throw new Error('Unknown fixture selection.');
const selectedFixtures = requestedFixtures.length ? settings.fixtures.filter(fixture => requestedFixtures.includes(fixture)) : settings.fixtures;
const previous = requestedFixtures.length ? JSON.parse(await readFile(join(directory, 'manifest.json'), 'utf8')) : null;
const chrome = process.env.CHROME_BINARY || '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome';
const temporary = await mkdtemp(join(tmpdir(), 'html-renderer-reference-'));
// Controls write their default labels, as "Submit", in the language of the browser, which the engine writes in en-US:
// Chrome on macOS takes it from AppleLanguages, not from --lang
const child = spawn(chrome, ['--headless', '--disable-gpu', '--hide-scrollbars', '--no-first-run', '--remote-debugging-pipe', `--user-data-dir=${join(temporary, 'profile')}`, '--lang=en-US', ...(process.platform === 'darwin' ? ['-AppleLanguages', '(en-US)'] : [])], { stdio: ['ignore', 'ignore', 'pipe', 'pipe', 'pipe'] });
let sequence = 0;
let incoming = '';
const exited = new Promise(resolve => child.once('exit', resolve));
const pending = new Map();
let errors = '';
child.stderr.on('data', data => { errors = (errors + data).slice(-4000); });
child.stdio[4].on('data', data => {
    incoming += data;
    let end;
    while ((end = incoming.indexOf('\0')) >= 0) {
        const message = JSON.parse(incoming.slice(0, end));
        incoming = incoming.slice(end + 1);
        if (!message.id || !pending.has(message.id)) continue;
        const { resolve, reject, timer } = pending.get(message.id);
        pending.delete(message.id);
        clearTimeout(timer);
        message.error ? reject(new Error(JSON.stringify(message.error))) : resolve(message.result);
    }
});
child.on('exit', code => {
    for (const { reject, timer } of pending.values()) {
        clearTimeout(timer);
        reject(new Error(`Chrome exited (${code}): ${errors}`));
    }
    pending.clear();
});
// The geometry cases with one line per measurement and per case: they would take a line per number
function geometryJson({ cases, metrics, runs, ...rest }) {
    const block = (entries, line) => entries.length ? `\n${entries.map(line).join(',\n')}\n  ` : '';
    const lines = [
        ` "metrics": {\n${Object.entries(metrics).map(([key, texts]) => `  ${JSON.stringify(key)}: {${block(Object.entries(texts), ([text, measurement]) => `   ${JSON.stringify(text)}:${JSON.stringify(measurement)}`)}}`).join(',\n')}\n }`,
        ` "runs": {\n${Object.entries(runs).map(([key, advances]) => `  ${JSON.stringify(key)}: [${block(advances, advance => `   ${JSON.stringify(advance)}`)}]`).join(',\n')}\n }`,
        ` "cases": [\n${cases.map(item => '  ' + JSON.stringify(item)).join(',\n')}\n ]`,
    ];

    return JSON.stringify(rest, null, 1).replace(/\n}$/, `,\n${lines.join(',\n')}\n}\n`);
}

function command(method, params = {}, sessionId) {
    return new Promise((resolve, reject) => {
        const id = ++sequence;
        const timer = setTimeout(() => { pending.delete(id); reject(new Error(`Timed out: ${method}`)); }, 30000);
        pending.set(id, { resolve, reject, timer });
        child.stdio[3].write(JSON.stringify({ id, method, params, ...(sessionId ? { sessionId } : {}) }) + '\0');
    });
}
const sha = bytes => createHash('sha256').update(bytes).digest('hex');

function capture() {
    const canvas = document.createElement('canvas');
    const context = canvas.getContext('2d');
    const metrics = Object.create(null);
    const normalMetrics = Object.create(null);
    const elements = Object.create(null);
    const probes = [];
    const properties = ['display', 'position', 'box-sizing', 'color', 'background-color', 'font-family', 'font-size', 'font-weight', 'font-style', 'line-height', 'letter-spacing', 'word-spacing', 'direction', 'margin-top', 'margin-right', 'margin-bottom', 'margin-left', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left', 'border-top-width', 'border-right-width', 'border-bottom-width', 'border-left-width', 'grid-template-columns', 'column-gap', 'row-gap', 'border-top-left-radius', 'border-top-right-radius', 'border-bottom-right-radius', 'border-bottom-left-radius'];
    const rectangle = rect => [rect.x, rect.y, rect.width, rect.height];
    const family = value => value.replace(/["']/g, '').replace(/\s*,\s*/g, ',').replace(/\s+/g, ' ').trim().toLowerCase();
    const number = value => Number.parseFloat(value) || 0;
    const signature = style => JSON.stringify([family(style.fontFamily), number(style.fontSize), number(style.fontWeight), style.direction, style.fontStyle, number(style.letterSpacing), number(style.wordSpacing)]);
    const record = (text, style) => {
        const key = signature(style);
        const output = metrics[key] ||= Object.create(null);
        if (!Object.hasOwn(normalMetrics, key)) {
            const probe = document.createElement('span');
            probe.style.cssText = `position:fixed;left:-10000px;top:0;display:inline-block;white-space:pre;margin:0;padding:0;border:0;width:max-content;height:auto;font:${style.fontStyle} ${style.fontWeight} ${style.fontSize} ${style.fontFamily};line-height:normal;letter-spacing:${style.letterSpacing};word-spacing:${style.wordSpacing};direction:${style.direction}`;
            probe.textContent = 'M';
            document.documentElement.append(probe);
            const height = probe.getBoundingClientRect().height;
            if (!Number.isFinite(height) || height < 0) throw new Error('The normal line-height probe is invalid.');
            normalMetrics[key] = { lineHeight: height, text: 'M', method: 'off-flow-independent-inline-block', computedFont: getComputedStyle(probe).font };
            probe.remove();
        }
        context.font = `${style.fontStyle} ${style.fontWeight} ${style.fontSize} ${style.fontFamily}`;
        context.direction = style.direction;
        context.fontKerning = style.fontKerning;
        context.letterSpacing = style.letterSpacing === 'normal' ? '0px' : style.letterSpacing;
        context.wordSpacing = style.wordSpacing === 'normal' ? '0px' : style.wordSpacing;
        const graphemes = [...new Intl.Segmenter('en', { granularity: 'grapheme' }).segment(text)].map(part => part.segment);
        if (graphemes.length > 128) return;
        for (let start = 0; start <= graphemes.length; ++start) {
            for (let end = start; end <= graphemes.length; ++end) {
                const part = graphemes.slice(start, end).join('');
                if (Object.hasOwn(output, part)) continue;
                const measured = context.measureText(part);
                output[part] = [measured.width, measured.fontBoundingBoxAscent, measured.fontBoundingBoxDescent];
            }
        }
    };
    for (const element of document.querySelectorAll('*')) {
        if (['STYLE', 'SCRIPT', 'HEAD', 'TITLE', 'META'].includes(element.tagName)) continue;
        const style = getComputedStyle(element);
        if (style.display === 'none') continue;
        const texts = [element.textContent, element.getAttribute('value'), element.getAttribute('placeholder')].filter(text => text !== null).map(text => text.replace(/[\t\r\n\f ]+/g, ' '));
        for (const text of texts) {
            record('0M -\u00a0\u200b', style);
            record(text, style);
            if (document.title === 'Browser defaults') {
                record(text, { ...Object.fromEntries(['fontStyle', 'fontWeight', 'fontSize', 'direction', 'fontKerning', 'letterSpacing', 'wordSpacing'].map(key => [key, style[key]])), fontFamily: 'sans-serif' });
            }
        }
    }
    for (const element of document.querySelectorAll('[data-reference]')) {
        const style = getComputedStyle(element);
        const range = document.createRange();
        range.selectNodeContents(element);
        const bounds = element.getBoundingClientRect();
        elements[element.id] = { bounds: rectangle(bounds), style: Object.fromEntries(properties.map(name => [name, style.getPropertyValue(name)])), textRectangles: [...range.getClientRects()].map(rectangle) };
        if (element.hasAttribute('data-paint')) {
            const corner = element.getAttribute('data-paint') === 'rounded-corner';
            const point = corner ? [bounds.x + .5 / devicePixelRatio, bounds.y + .5 / devicePixelRatio] : [element.getAttribute('data-paint') === 'outside-right' ? bounds.right + 4 : bounds.x + bounds.width / 2, bounds.y + bounds.height / 2];
            const devicePixel = point.map(value => Math.floor(value * devicePixelRatio));
            const probe = { element: element.id, point, devicePixel, pixelCenter: devicePixel.map(value => (value + .5) / devicePixelRatio) };
            // This causal control is deliberately limited to the fixed solid-paint microfixture.
            const overlay = document.getElementById('overlay');
            if (document.title === 'Solid paint scopes' && overlay?.contains(element)) {
                const opacity = Number(getComputedStyle(overlay).opacity);
                const center = probe.pixelCenter;
                const interior = [overlay, document.getElementById('stripe')].every(node => { const box = node.getBoundingClientRect(); return Math.min(Math.abs(center[0] - box.left), Math.abs(center[0] - box.right), Math.abs(center[1] - box.top), Math.abs(center[1] - box.bottom)) > 1 / devicePixelRatio; });
                if (opacity > 0 && opacity < 1 && interior) {
                    const base = document.getElementById('base');
                    const stripe = document.getElementById('stripe');
                    const control = new OffscreenCanvas(innerWidth * devicePixelRatio, innerHeight * devicePixelRatio);
                    const paint = control.getContext('2d');
                    paint.scale(devicePixelRatio, devicePixelRatio);
                    paint.fillStyle = 'white'; paint.fillRect(0, 0, innerWidth, innerHeight);
                    const fill = (target, node) => { const box = node.getBoundingClientRect(); target.fillStyle = getComputedStyle(node).backgroundColor; target.fillRect(box.x, box.y, box.width, box.height); };
                    fill(paint, base);
                    const layer = new OffscreenCanvas(control.width, control.height);
                    const group = layer.getContext('2d'); group.scale(devicePixelRatio, devicePixelRatio);
                    fill(group, overlay); fill(group, stripe);
                    paint.save(); paint.setTransform(1, 0, 0, 1, 0, 0); paint.globalAlpha = opacity; paint.drawImage(layer, 0, 0); paint.restore();
                    const isolated = [...paint.getImageData(...devicePixel, 1, 1).data];
                    paint.fillStyle = 'white'; paint.fillRect(0, 0, innerWidth, innerHeight); fill(paint, base);
                    paint.globalAlpha = opacity; fill(paint, overlay); fill(paint, stripe); paint.globalAlpha = 1;
                    probe.opacityControl = { kind: 'isolated-solid-group', opacity, isolated, nonisolated: [...paint.getImageData(...devicePixel, 1, 1).data] };
                }
            }
            probes.push(probe);
            if (corner) {
                const center = [bounds.x + bounds.width / 2, bounds.y + bounds.height / 2];
                const pixel = center.map(value => Math.floor(value * devicePixelRatio));
                probes.push({ element: element.id, point: center, devicePixel: pixel, pixelCenter: pixel.map(value => (value + .5) / devicePixelRatio) });
            }
        }
    }
    const normal = document.createElement('span');
    normal.style.cssText = 'position:absolute;display:inline-block;font:normal 400 16px Arial;line-height:normal';
    normal.textContent = 'M';
    document.body.append(normal);
    const normalLineHeight = normal.getBoundingClientRect().height;
    normal.remove();
    return { userAgent: navigator.userAgent, devicePixelRatio, viewport: [innerWidth, innerHeight], clientWidth: document.documentElement.clientWidth, elements, metrics, normalMetrics, probes, normalLineHeight };
}

function prepareMarquee(html) {
    document.head.innerHTML = '';
    document.body.innerHTML = html;
    const element = document.getElementById('m');
    element.stop();
    element.start();
    return new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(() => {
        const style = getComputedStyle(element);
        const context = document.createElement('canvas').getContext('2d');
        context.font = style.font;
        resolve({ viewport: [innerWidth, innerHeight, devicePixelRatio], clientWidth: document.documentElement.clientWidth, advance: context.measureText('0').width, display: style.display, overflow: style.overflow, whiteSpace: style.whiteSpace, amount: element.scrollAmount, delay: element.scrollDelay, trueSpeed: element.hasAttribute('truespeed') });
    })));
}

async function captureMarquee(mode, contentSelector) {
    const range = document.createRange();
    const element = document.getElementById('m');
    const text = document.createTreeWalker(element, NodeFilter.SHOW_TEXT).nextNode();
    if (!text) throw new Error('Missing authored marquee text.');
    range.selectNodeContents(text);
    const content = contentSelector ? element.querySelector(contentSelector) : null;
    if (contentSelector && !content) throw new Error('Missing marquee content witness.');
    const rectangle = () => { const r = range.getBoundingClientRect(); return [r.x, r.y, r.width, r.height]; };
    if (mode === 'dimensions') {
        const r = document.getElementById('m').getBoundingClientRect();
        return { rect: [r.x, r.y, r.width, r.height] };
    }
    if (mode === 'static') {
        if (this.getAnimations().length) throw new Error('Static marquee unexpectedly animates.');
        return { rect: rectangle(), transform: getComputedStyle(this).transform };
    }
    if (mode === 'finite') {
        const first = this.getAnimations().find(animation => animation.playState !== 'finished');
        if (!first) throw new Error('Missing native finite marquee animation.');
        const start = new DOMMatrixReadOnly(first.effect.getKeyframes()[0].transform);
        const initial = rectangle();
        const origin = [initial[0] - start.e, initial[1] - start.f];
        const sequence = [];
        for (let step = 0; step < 4; ++step) {
            const animation = this.getAnimations().find(animation => animation.playState !== 'finished');
            if (!animation) break;
            const trajectory = { frames: animation.effect.getKeyframes(), timing: animation.effect.getTiming() };
            animation.finish();
            await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)));
            sequence.push(trajectory);
            if (!this.getAnimations().some(animation => animation.playState !== 'finished')) return { sequence, final: rectangle(), origin };
        }
        throw new Error('Native finite marquee did not finish.');
    }
    const animations = this.getAnimations();
    const animation = animations.filter(animation => animation.playState !== 'finished').at(-1) || animations.at(-1);
    for (const other of animations) if (other !== animation) other.cancel();
    if (!animation) {
        const element = document.getElementById('m');
        if (element.scrollAmount !== 0 && !(element.scrollDelay === 0 && element.hasAttribute('truespeed'))) throw new Error('Missing native marquee animation.');
        return { keyframes: [], timing: { duration: 0 }, samplingDuration: 0, samples: [{ fraction: 0, rect: rectangle() }] };
    }
    const timing = animation.effect.getTiming();
    const samplingDuration = Math.max(1, timing.duration);
    animation.onfinish = null;
    if (samplingDuration !== timing.duration) animation.effect.updateTiming({ duration: samplingDuration });
    animation.pause();
    await animation.ready;
    for (const other of this.getAnimations()) if (other !== animation) other.cancel();
    const keyframes = animation.effect.getKeyframes();
    const start = new DOMMatrixReadOnly(keyframes[0].transform);
    const end = new DOMMatrixReadOnly(keyframes[1].transform);
    animation.currentTime = 0;
    const initial = rectangle();
    const origin = [initial[0] - start.e, initial[1] - start.f];
    const samples = [0, .25, .5, .75, 1].map(fraction => {
        animation.currentTime = samplingDuration * fraction;
        const actual = new DOMMatrixReadOnly(getComputedStyle(this).transform);
        if (Math.abs(actual.e - (start.e + (end.e - start.e) * fraction)) > .001 || Math.abs(actual.f - (start.f + (end.f - start.f) * fraction)) > .001) throw new Error('Sampled native animation does not own the computed transform.');
        const sample = { fraction, rect: rectangle() };
        if (content) { const r = content.getBoundingClientRect(); sample.contentRect = [r.x, r.y, r.width, r.height]; }
        return sample;
    });
    return { keyframes, timing, samplingDuration, origin, samples };
}


// The texts of the ::before, ::after and ::marker of every element as Chrome lays them out, counters and quotes included,
// which no DOM interface gives: from the layout tree of a DOM snapshot into window.hrGeneratedTexts, a map from each
// element to its texts by pseudo-element ("before-marker" for the marker of a ::before list item)
async function recordGeneratedTexts(sessionId) {
    await command('Runtime.evaluate', { expression: 'document.fonts.ready.then(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))))', awaitPromise: true }, sessionId);
    const snapshot = await command('DOMSnapshot.captureSnapshot', { computedStyles: [] }, sessionId);
    const texts = new Map();
    for (const document of snapshot.documents) {
        const { nodes, layout } = document;
        const pseudos = new Map((nodes.pseudoType?.index || []).map((node, index) => [node, snapshot.strings[nodes.pseudoType.value[index]]]));
        layout.nodeIndex.forEach((node, index) => {
            if (!pseudos.has(node) || layout.text[index] < 0) return;
            const names = [];
            let owner = node;
            for (; pseudos.has(owner); owner = nodes.parentIndex[owner]) names.unshift(pseudos.get(owner));
            const name = names.join('-');
            const backend = nodes.backendNodeId[owner];
            if (!texts.has(backend)) texts.set(backend, {});
            texts.get(backend)[name] = (texts.get(backend)[name] ?? '') + snapshot.strings[layout.text[index]];
        });
    }
    for (const [backendNodeId, generated] of texts) {
        const { object } = await command('DOM.resolveNode', { backendNodeId }, sessionId);
        await command('Runtime.callFunctionOn', { objectId: object.objectId, functionDeclaration: 'function (texts) { (window.hrGeneratedTexts ||= new Map()).set(this, texts); }', arguments: [{ value: generated }] }, sessionId);
    }
}

function captureGeometry() {
    // The text a date or time input shows for its value or its placeholders, like ControlValue::temporalDisplay()
    function temporalDisplay(element) {
        const type = element.type;
        const value = element.value;
        const pad = (number, digits) => String(number).padStart(digits, '0');
        const step = Number(element.getAttribute('step'));
        // with the seconds and milliseconds its step or its minimum has, like ControlValue::timeFields()
        const minimum = /(?:^|T)\d{2}:\d{2}(?::(\d{2})(?:\.(\d{1,3}))?)?$/.exec(type === 'time' || type === 'datetime-local' ? element.min : '');
        const minimumFraction = minimum ? Number((minimum[2] ?? '').padEnd(3, '0')) : 0;
        const seconds = step > 0 && step % 60 !== 0 || minimum !== null && (Number(minimum[1] ?? 0) !== 0 || minimumFraction !== 0);
        const milliseconds = step > 0 && step % 1 !== 0 || minimumFraction !== 0;
        const clock = (time) => {
            const match = /^(\d{2}):(\d{2})(?::(\d{2})(?:\.(\d{1,3}))?)?$/.exec(time ?? '');
            if (!match) return '--:--' + (seconds ? ':--' + (milliseconds ? '.---' : '') : '') + ' --';
            const [hour, minute, second, fraction] = [Number(match[1]), Number(match[2]), Number(match[3] ?? 0), Number((match[4] ?? '').padEnd(3, '0'))];
            const showSeconds = seconds || second !== 0 || fraction !== 0;
            const showFraction = milliseconds || fraction !== 0;
            return pad(hour % 12 || 12, 2) + ':' + pad(minute, 2) + (showSeconds ? ':' + pad(second, 2) + (showFraction ? '.' + pad(fraction, 3) : '') : '') + (hour < 12 ? ' AM' : ' PM');
        };
        const date = (text) => {
            const match = /^(\d{4,})-(\d{2})-(\d{2})$/.exec(text ?? '');
            return match ? match[2] + '/' + match[3] + '/' + pad(Number(match[1]), 4) : 'mm/dd/yyyy';
        };
        const months = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
        if (type === 'date') return date(value);
        if (type === 'time') return clock(value);
        if (type === 'datetime-local') return value ? date(value.slice(0, value.indexOf('T'))) + ', ' + clock(value.slice(value.indexOf('T') + 1)) : 'mm/dd/yyyy, ' + clock('');
        if (type === 'month') {
            const match = /^(\d{4,})-(\d{2})$/.exec(value);
            return match ? months[Number(match[2]) - 1] + ' ' + pad(Number(match[1]), 4) : '--------- ----';
        }
        const match = /^(\d{4,})-W(\d{2})$/.exec(value);
        return match ? 'Week ' + match[2] + ', ' + pad(Number(match[1]), 4) : 'Week --, ----';
    }
    const root = document.getElementById('root') || document.documentElement;
    const origin = root.getBoundingClientRect();
    const boxes = {};
    for (const element of document.querySelectorAll('[id]')) {
        boxes[element.id] = [...element.getClientRects()].map(rect => [rect.x - origin.x, rect.y - origin.y, rect.width, rect.height]);
    }
    const canvas = document.createElement('canvas').getContext('2d');
    const metrics = {};
    const normalMetrics = {};
    const runs = {};
    const advances = {};
    const fonts = {};
    const family = value => value.replace(/["']/g, '').replace(/\s*,\s*/g, ',').replace(/\s+/g, ' ').trim().toLowerCase();
    const number = value => Number.parseFloat(value) || 0;
    const graphemes = text => [...new Intl.Segmenter('en', { granularity: 'grapheme' }).segment(text)].map(part => part.segment);
    // The grapheme of a text next to another in a run, with the format characters (zero-width space, joiners...) between
    // them, which the shaper passes over, as InlineKerning reads it: a soft hyphen, which may show a hyphen, is no part
    const lastGrapheme = text => {
        const format = text.match(/[^\P{Cf}\u00AD]*$/u)[0];

        return (graphemes(text.slice(0, text.length - format.length)).at(-1) ?? '') + format;
    };
    const firstGrapheme = text => text.match(/^(?:[^\P{Cf}\u00AD]|\p{M})*/u)[0] + (graphemes(text.replace(/^(?:[^\P{Cf}\u00AD]|\p{M})*/u, ''))[0] ?? '');
    // The text of a ::before or ::after: as Chrome laid it out for a scene that records generated texts, or else the
    // strings of its content, their escapes decoded
    const scrollButtons = ['::scroll-button(up)', '::scroll-button(left)', '::scroll-button(right)', '::scroll-button(down)'];
    const generatedText = (element, pseudo, style) => style.display === 'none' ? '' : window.hrGeneratedTexts?.get(element)?.[pseudo.slice(2)]
        ?? (window.hrGeneratedTexts ? '' : [...style.content.matchAll(/"((?:[^"\\]|\\.)*)"/g)].map(match => match[1].replace(/\\([0-9a-f]{1,6}) ?|\\(.)/gi, (escape, hex, character) => hex ? String.fromCodePoint(parseInt(hex, 16)) : character)).join(''));
    const keyOf = style => JSON.stringify([family(style.fontFamily), number(style.fontSize), number(style.fontWeight), style.direction, style.fontStyle, number(style.letterSpacing), number(style.wordSpacing)]);
    const fontOf = style => `font:${style.fontStyle} ${style.fontWeight} ${style.fontSize} ${style.fontFamily};letter-spacing:${style.letterSpacing};word-spacing:${style.wordSpacing};direction:${style.direction}`;
    // Probes live in a shadow tree, out of reach of the scene's style sheets
    const host = document.createElement('div');
    host.style.cssText = 'all:initial;position:fixed;left:-100000px;top:0';
    const shadow = host.attachShadow({ mode: 'open' });
    document.documentElement.append(host);
    const normal = (style, key) => {
        if (Object.hasOwn(normalMetrics, key)) return;
        const probe = document.createElement('span');
        probe.style.cssText = `position:fixed;left:-10000px;top:0;display:inline-block;white-space:pre;margin:0;padding:0;border:0;width:max-content;height:auto;${fontOf(style)};line-height:normal`;
        probe.textContent = 'M';
        shadow.append(probe);
        // The x-height that vertical-align: middle uses: twice the rise of an empty middle-aligned box above the baseline
        const line = document.createElement('div');
        line.style.cssText = `position:fixed;left:-10000px;top:0;white-space:pre;margin:0;padding:0;border:0;${fontOf(style)};line-height:normal`;
        line.innerHTML = '<span style="display:inline-block;width:0;height:0;vertical-align:baseline"></span><span style="display:inline-block;width:0;height:0;vertical-align:middle"></span>';
        shadow.append(line);
        normalMetrics[key] = { lineHeight: probe.getBoundingClientRect().height, xHeight: 2 * (line.firstChild.getBoundingClientRect().top - line.lastChild.getBoundingClientRect().top) };
        // A scene that asks for it records the x-height itself, which sizes the ex unit, from a box 1000ex tall: the probe
        // above gives it in layout units, as vertical-align: middle rounds its half
        if (document.querySelector('[data-x-height]')) {
            const box = document.createElement('div');
            box.style.cssText = `position:fixed;left:-10000px;top:0;margin:0;padding:0;border:0;width:0;height:1000ex;${fontOf(style)}`;
            shadow.append(box);
            normalMetrics[key].xHeight = box.getBoundingClientRect().height / 1000;
            box.remove();
        }
        // and the cap height, which sizes the cap unit, from a box 1000cap tall
        if (document.querySelector('[data-cap-height]')) {
            const box = document.createElement('div');
            box.style.cssText = `position:fixed;left:-10000px;top:0;margin:0;padding:0;border:0;width:0;height:1000cap;${fontOf(style)}`;
            shadow.append(box);
            normalMetrics[key].capHeight = box.getBoundingClientRect().height / 1000;
            box.remove();
        }
        probe.remove();
        line.remove();
    };
    // Every run of whole words of a text, and every substring of each word, as the engine may measure either
    const addWords = (parts, content) => {
        // A text with soft hyphens is measured without them too, and with the hyphen a line break after one shows
        const words = (content.includes('\u00AD') ? `${content} ${content.replaceAll('\u00AD', '')} ${content.replaceAll('\u00AD', ' ')}` : content).split(/[\t\r\n\f ]+/);
        parts.texts.add('');
        for (let start = 0; start < words.length; ++start) {
            for (let end = start + 1; end <= words.length && end - start <= 12; ++end) {
                const run = words.slice(start, end).join(' ');
                parts.texts.add(run); parts.texts.add(run + ' '); parts.texts.add(' ' + run); parts.texts.add(' ' + run + ' ');
                if (content.includes('\u00AD')) { parts.texts.add(run + '-'); parts.texts.add(' ' + run + '-'); }
            }
            const letters = graphemes(words[start]);
            for (let from = 0; from < letters.length; ++from) for (let to = from + 1; to <= letters.length; ++to) parts.texts.add(letters.slice(from, to).join(''));
            if (content.includes('\u00AD')) {
                parts.texts.add('-');
                for (let from = 0; from < letters.length; ++from) for (let to = from + 1; to <= letters.length; ++to) parts.texts.add(letters.slice(from, to).join('') + '-');
            }
        }
        // A line may break after a zero-width space too: the runs of the pieces cut there and at spaces
        if (content.includes('\u200B')) {
            const pieces = content.replace(/[\t\r\n\f ]+/g, ' ').split(/(?<=[ \u200B])/);
            for (let start = 0; start < pieces.length; ++start) {
                for (let end = start + 1; end <= pieces.length && end - start <= 12; ++end) {
                    const run = pieces.slice(start, end).join('');
                    parts.texts.add(run); parts.texts.add(' ' + run); parts.texts.add(run.replace(/ $/, ''));
                }
            }
        }
        parts.texts.add(' ');
    };
    for (const element of [document.documentElement, ...document.body.querySelectorAll('*')]) {
        const style = getComputedStyle(element);
        if (style.display === 'none') continue;
        const key = keyOf(style);
        const parts = fonts[key] ||= { style, texts: new Set(), triples: new Set() };
        normal(style, key);
        // The label of a button-like input is its value, or the default label the type gives it, and the alternative text
        // of an image button without its image its alt, its title, its value or the label of a submit button, and the text of
        // a color well its value
        const label = element.matches('input[type=button i], input[type=submit i], input[type=reset i]') ? (element.hasAttribute('value') ? element.value : { submit: 'Submit', reset: 'Reset' }[element.type] ?? '')
            : element.matches('input[type=image i]') ? element.getAttribute('alt') ?? element.getAttribute('title') ?? element.getAttribute('value') ?? 'Submit'
            : element.matches('input[type=color i]') ? element.value : null;
        const content = element === document.documentElement ? '' : label ?? element.textContent;
        addWords(parts, content);
        // The strings of the content of its ::before, ::after and scroll buttons, in their own fonts
        for (const pseudo of ['::before', '::after', ...scrollButtons]) {
            const generatedStyle = getComputedStyle(element, pseudo);
            const generated = generatedText(element, pseudo, generatedStyle);
            if (generated === '') continue;
            const generatedKey = keyOf(generatedStyle);
            normal(generatedStyle, generatedKey);
            addWords(fonts[generatedKey] ||= { style: generatedStyle, texts: new Set(), triples: new Set() }, generated);
            // and the marker text of one that is a list item
            const marker = window.hrGeneratedTexts?.get(element)?.[pseudo.slice(2) + '-marker'];
            if (marker) addWords(fonts[generatedKey], marker);
        }
        // The placeholders, values and literal texts of the fields of a date or time input, which size it
        if (element.matches('input[type=date i], input[type=datetime-local i], input[type=month i], input[type=week i], input[type=time i]')) {
            const max = element.getAttribute('max') ?? '';
            const year = /^\d{4,}/.test(max) ? String(parseInt(max, 10)) : '275760';
            for (const text of ['mm', '12', '/', 'dd', '31', 'yyyy', year, ', ', '--', '59', ':', '.', '---', '999', ' ', 'AM', 'PM', '23', '---------', '----', 'Week ', '53',
                'January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December']) parts.texts.add(text);
            // and the text the engine shows for its value or placeholders, as its fields do in English (United States), with
            // each run of its words
            const shown = temporalDisplay(element);
            const words = shown.split(' ');
            for (let start = 0; start < words.length; ++start) {
                for (let end = start + 1; end <= words.length; ++end) {
                    const run = words.slice(start, end).join(' ');
                    parts.texts.add(run); parts.texts.add(run + ' '); parts.texts.add(' ' + run); parts.texts.add(' ' + run + ' ');
                }
            }
        }
        // The characters whose advances size a text field
        if (element.matches('input, textarea')) {
            parts.texts.add('x'); parts.texts.add('0');
            // and the run of as many zeros as it has characters
            const characters = element.matches('textarea') ? element.cols : element.size;
            if (characters > 1 && characters <= 1000) parts.texts.add('0'.repeat(characters));
        }
        // The mark of a checked checkbox or radio button of a native look, which Chrome paints and the engine lays out as a glyph
        if (element.matches('input[type=checkbox i], input[type=radio i]') && element.checked && style.appearance !== 'none') parts.texts.add(element.type === 'checkbox' ? '✓' : '●');
        // A scene that asks for them records the unshaped advances of the glyphs of "x" and "0" in every font
        if (document.querySelector('[data-glyph-advances]')) parts.advances = true;
        // List markers
        if (style.display.includes('list-item')) {
            for (const marker of ['•', '◦', '▪', '▸', '▾']) { parts.texts.add(marker); parts.texts.add(marker + ' '); }
            for (let number = 0; number <= 20; ++number) { parts.texts.add(`${number}.`); parts.texts.add(`${number}. `); }
            // The font of a styled ::marker, whose ascent sizes a disc, circle or square
            const markerStyle = getComputedStyle(element, '::marker');
            const markerKey = keyOf(markerStyle);
            if (markerKey !== key) {
                normal(markerStyle, markerKey);
                (fonts[markerKey] ||= { style: markerStyle, texts: new Set(), triples: new Set() }).texts.add('');
            }
            // and the text Chrome gives the marker
            const marker = window.hrGeneratedTexts?.get(element)?.marker;
            if (marker) addWords(fonts[markerKey], marker);
        }
        // Preserved white space is measured as authored, line by line
        if (element !== document.documentElement && !style.whiteSpaceCollapse.startsWith('collapse')) {
            for (const line of element.textContent.split('\n')) parts.texts.add(line);
        }
    }
    // The pieces of one shaped run a line may hold apart (words placed one by one, texts of adjacent inline elements) with
    // the graphemes around them: each text node's word runs between the graphemes of the collapsed text flow of its
    // inline formatting context (the nearest box that is not inline) before and after
    const flows = new Map();
    // The texts in source order, with the strings of the content of ::before and ::after where they go
    const texts = [];
    const visit = element => {
        const generated = pseudo => {
            const style = getComputedStyle(element, pseudo);
            const text = generatedText(element, pseudo, style);
            // A generated box of another display than inline holds a flow of its own
            if (text !== '') texts.push({ data: text, element, style, context: style.display === 'inline' ? null : {} });
        };
        // The marker that Chrome gives a list item in a scene that records generated texts, in the line of an inside one
        const marker = window.hrGeneratedTexts?.get(element)?.marker;
        if (marker) {
            const style = getComputedStyle(element, '::marker');
            texts.push({ data: marker, element, style, context: style.listStylePosition === 'inside' ? null : {}, marker: true });
        }
        generated('::before');
        for (const child of element.childNodes) {
            if (child.nodeType === Node.TEXT_NODE) texts.push({ data: child.data, element, style: getComputedStyle(element), context: null });
            else if (child.nodeType === Node.ELEMENT_NODE) visit(child);
        }
        generated('::after');
        // whose scroll buttons are boxes of their own after it
        for (const pseudo of scrollButtons) generated(pseudo);
    };
    visit(document.body);
    for (const { data, element, style, context: own, marker } of texts) {
        // A marker keeps its spaces, as white-space: pre does
        if (style.display === 'none' || !marker && !style.whiteSpaceCollapse.startsWith('collapse')) continue;
        let context = own ?? element;
        while (null === own && context.parentElement && getComputedStyle(context).display === 'inline') context = context.parentElement;
        if (!flows.has(context)) flows.set(context, []);
        const text = data.replace(/[\t\r\n\f ]+/g, ' ');
        flows.get(context).push({ text, key: keyOf(style) });
        // The words of the text node itself, which may start or end inside a word of its element
        const words = (text.includes('\u00AD') ? `${text} ${text.replaceAll('\u00AD', '')} ${text.replaceAll('\u00AD', ' ')}` : text).split(' ');
        for (let start = 0; start < words.length; ++start) {
            for (let end = start + 1; end <= words.length && end - start <= 12; ++end) {
                const run = words.slice(start, end).join(' ');
                for (const part of [run, run + ' ', ' ' + run, ' ' + run + ' ', ...(text.includes('\u00AD') ? [run + '-', ' ' + run + '-'] : [])]) fonts[keyOf(style)]?.texts.add(part);
            }
        }
    }
    for (const flow of flows.values()) flow.forEach(({ text, key }, index) => {
        // The texts beside it, and those that reach through texts of format characters alone, which the shaper kerns
        // through when it lays out the run
        const beside = (step, through) => {
            let found = '';
            for (let at = index + step; flow[at]; at += step) {
                found = step > 0 ? found + flow[at].text : flow[at].text + found;
                if (!through || !/^[^\P{Cf}\u00AD]+$/u.test(flow[at].text)) break;
            }

            return found;
        };
        for (const through of new Set([false, true].filter(value => !value || /^[^\P{Cf}\u00AD]+$/u.test(flow[index - 1]?.text ?? '') || /^[^\P{Cf}\u00AD]+$/u.test(flow[index + 1]?.text ?? '')))) {
            const before = beside(-1, through);
            const after = beside(1, through);
            // Scripts written without spaces break between the words of a dictionary as well
            const complex = /[\u0E00-\u0EFF\u1000-\u109F\u1780-\u17FF\u1950-\u19DF\u1A20-\u1AAF\uA9E0-\uA9FF\uAA60-\uAADF]/;
            // A line may break after a zero-width space, which cuts the text there as at a space
            const tokens = text.split(/( |(?<=\u200B))/).filter(token => token !== '' && token !== undefined).flatMap(token => complex.test(token) ? [...new Intl.Segmenter('th', { granularity: 'word' }).segment(token)].map(part => part.segment) : [token]);
            for (let start = 0; start < tokens.length; ++start) {
                for (let end = start + 1; end <= tokens.length && end - start <= 24; ++end) {
                    const piece = tokens.slice(start, end).join('');
                    // A few tokens reach past the format characters next to the piece, and on to the texts beside
                    const previous = lastGrapheme(start > 0 ? (start <= 8 ? before : '') + tokens.slice(Math.max(0, start - 8), start).join('') : before.replace(/ $/, piece.startsWith(' ') ? '' : ' '));
                    const next = firstGrapheme(end < tokens.length ? tokens.slice(end, end + 8).join('') + (end + 8 >= tokens.length ? after : '') : piece.endsWith(' ') ? after.replace(/^ /, '') : after);
                    for (const [p, n] of [[previous, next], [previous, ''], ['', next]]) {
                        for (const variant of new Set([piece, piece.replace(/ $/, ''), piece.replace(/^ /, '')])) {
                            if (variant !== '') fonts[key]?.triples.add(JSON.stringify([p, variant, n]));
                        }
                    }
                }
            }
            // A scene that breaks words between their graphemes (overflow-wrap) asks for each grapheme between its neighbors
            if (document.querySelector('[data-grapheme-runs]')) {
                const letters = [graphemes(before).at(-1) ?? '', ...graphemes(text), graphemes(after)[0] ?? ''];
                for (let index = 1; index < letters.length - 1; ++index) {
                    if (letters[index] === ' ') continue;
                    for (const [p, n] of [[letters[index - 1], letters[index + 1]], [letters[index - 1], ''], ['', letters[index + 1]]]) fonts[key]?.triples.add(JSON.stringify([p, letters[index], n]));
                }
            }
        }
    });
    // Text without right-to-left letters in a right-to-left element is shaped in a left-to-right run: its pieces are
    // measured again in one, under the left-to-right key, with their widths alone
    const rightToLeft = /[\p{Script=Hebrew}\p{Script=Arabic}\p{Script=Syriac}\p{Script=Thaana}\p{Script=Nko}\p{Script=Samaritan}\p{Script=Mandaic}\u200F\u202B\u202E\u2067]/u;
    for (const { style, triples } of Object.values(fonts)) {
        if (style.direction !== 'rtl') continue;
        const ltr = Object.fromEntries(['fontFamily', 'fontSize', 'fontWeight', 'fontStyle', 'letterSpacing', 'wordSpacing'].map(name => [name, style[name]]));
        ltr.direction = 'ltr';
        const key = keyOf(ltr);
        const parts = fonts[key] ||= { style: ltr, texts: new Set(), triples: new Set() };
        for (const triple of triples) {
            if (rightToLeft.test(triple)) continue;
            parts.triples.add(triple);
            parts.texts.add(JSON.parse(triple)[1]);
        }
        normal(ltr, key);
    }
    // A scene that asks for them records the em box of the fonts of each text, which ruby stacks its runs by, to the
    // pixel as Chrome uses it: the ascent and descent of the font less the whole pixels by which they pass the em box.
    // Chrome tells them by stacking an annotation on the text as a ruby base, over and under it: a Hiragino Sans
    // annotation of 16px, whose em box holds its ascent and descent, touches the em box of the text.
    const emBoxes = (style, texts, output, vertical) => {
        canvas.font = '16px "Hiragino Sans"';
        const reference = canvas.measureText('x');
        if (reference.fontBoundingBoxAscent !== 14 || reference.fontBoundingBoxDescent !== 2) throw new Error('Recording em boxes needs the Hiragino Sans font.');
        const box = document.createElement('div');
        box.style.cssText = 'position:fixed;left:-100000px;top:0;width:max-content';
        const probes = [];
        for (const text of texts) {
            if (text.trim() === '' || text.includes('\n')) continue;
            const pair = ['over', 'under'].map(position => {
                const line = document.createElement('div');
                line.style.cssText = `white-space:pre;margin:0;padding:0;border:0;${fontOf(style)};line-height:normal;ruby-position:${position}`;
                const ruby = document.createElement('ruby');
                const annotation = document.createElement('rt');
                annotation.style.cssText = 'font:16px "Hiragino Sans";letter-spacing:normal;word-spacing:normal;margin:0;padding:0;border:0';
                annotation.textContent = 'x';
                ruby.append(text, annotation);
                line.append(ruby);
                box.append(line);
                return [ruby.firstChild, annotation.firstChild];
            });
            probes.push([text, pair]);
        }
        shadow.append(box);
        const bounds = node => {
            const range = document.createRange();
            range.selectNodeContents(node);
            return range.getBoundingClientRect();
        };
        for (const [text, [[overBase, overAnnotation], [underBase, underAnnotation]]] of probes) {
            const over = Math.round(bounds(overAnnotation).bottom - bounds(overBase).top);
            const under = Math.round(bounds(underBase).bottom - bounds(underAnnotation).top);
            output[text].push(vertical.fontBoundingBoxAscent - over, vertical.fontBoundingBoxDescent - under);
        }
        box.remove();
    };
    // Widths of whole texts laid out as one run (Canvas shapes word by word and drops the kerning across spaces), and the
    // advance of each triple's middle text between its neighbors in three adjacent spans: Chrome's share of the run
    for (const [key, { style, texts, triples }] of Object.entries(fonts)) {
        const output = metrics[key] ||= {};
        canvas.font = `${style.fontStyle} ${style.fontWeight} ${style.fontSize} ${style.fontFamily}`;
        const vertical = canvas.measureText('M');
        const box = document.createElement('div');
        box.style.cssText = 'position:fixed;left:-100000px;top:0;width:max-content';
        const probes = [];
        for (const text of [...texts, ...triples]) {
            const parts = texts.has(text) ? ['', text, ''] : JSON.parse(text);
            const line = document.createElement('div');
            line.style.cssText = `white-space:pre;margin:0;padding:0;border:0;${fontOf(style)};line-height:normal;unicode-bidi:isolate`;
            for (const part of parts) {
                const span = document.createElement('span');
                span.textContent = part;
                line.append(span);
            }
            box.append(line);
            probes.push([text, texts.has(text), line.children[1].firstChild]);
        }
        shadow.append(box);
        const width = node => {
            if (!node) return 0;
            const range = document.createRange();
            range.selectNodeContents(node);
            const rects = [...range.getClientRects()];
            return rects.length ? Math.max(...rects.map(rect => rect.right)) - Math.min(...rects.map(rect => rect.left)) : 0;
        };
        const advances = runs[key] = [];
        for (const [text, whole, node] of probes) {
            if (whole) output[text] = [width(node), vertical.fontBoundingBoxAscent, vertical.fontBoundingBoxDescent];
            else advances.push([...JSON.parse(text), width(node)]);
        }
        box.remove();
        if (document.querySelector('[data-em-box]')) emBoxes(style, texts, output, vertical);
    }
    // The unshaped advance of "x" as Chrome's average character of a text field: the width that each column adds to a
    // textarea, rounded up to a whole pixel from a half as in fields, in a font whose first family names none, as Chrome
    // distrusts the average of some families. The unshaped advance of "0" is the ch unit.
    for (const [key, { style, advances: wanted }] of Object.entries(fonts)) {
        if (!wanted) continue;
        const font = `${fontOf(style)};font-family:hr-no-such-family,${style.fontFamily}`;
        const columns = count => {
            const probe = document.createElement('textarea');
            probe.cols = count;
            probe.style.cssText = `position:fixed;left:-100000px;top:0;margin:0;padding:0;border:0;box-sizing:content-box;overflow:hidden;${font}`;
            shadow.append(probe);
            const width = probe.getBoundingClientRect().width;
            probe.remove();
            return width;
        };
        const zero = document.createElement('div');
        zero.style.cssText = `position:fixed;left:-100000px;top:0;width:10000ch;${font}`;
        shadow.append(zero);
        advances[key] = { x: (columns(20000) - columns(10000)) / 10000, 0: zero.getBoundingClientRect().width / 10000 };
        zero.remove();
    }
    host.remove();

    return { clientWidth: document.documentElement.clientWidth, viewport: [window.innerWidth, window.innerHeight, window.devicePixelRatio], boxes, metrics, normalMetrics, runs, advances, emBoxes: null !== document.querySelector('[data-em-box]') };
}

function captureColumnBoxes() {
    const root = document.getElementById('root');
    if (!root) throw new Error('Missing column reference container.');
    const origin = root.getBoundingClientRect();
    const boxes = {};
    for (const element of root.querySelectorAll('[id]')) {
        boxes[element.id] = [...element.getClientRects()].map(rect => [rect.x - origin.x, rect.y - origin.y, rect.width, rect.height]);
    }

    return { clientWidth: document.documentElement.clientWidth, viewport: [window.innerWidth, window.innerHeight, window.devicePixelRatio], boxes };
}

function captureFloatWrapping() {
    const root = document.getElementById('root');
    if (!root) throw new Error('Missing float reference container.');
    const canvas = document.createElement('canvas');
    const context = canvas.getContext('2d');
    context.font = getComputedStyle(root).font;
    const advance = context.measureText('0').width;
    const walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT);
    const glyphs = [];
    while (walker.nextNode()) {
        const node = walker.currentNode;
        if (node.parentElement.closest('style,script')) continue;
        for (let index = 0; index < node.length; ++index) {
            const range = document.createRange();
            range.setStart(node, index);
            range.setEnd(node, index + 1);
            const bounds = range.getBoundingClientRect();
            if (bounds.width > 0) glyphs.push({ text: node.data.slice(index, index + 1), x: bounds.x, y: bounds.y, width: bounds.width, height: bounds.height });
        }
    }
    if (!(advance > 0) || !glyphs.length || glyphs[0].text !== 'F') throw new Error('Missing source glyph origin or advance.');
    const origin = glyphs[0].y;
    const lines = [];
    for (const glyph of glyphs) {
        const y = (glyph.y - origin) / 16;
        let line = lines.find(candidate => Math.abs(candidate.y - y) < .00001);
        if (!line) { line = { y, glyphs: [] }; lines.push(line); }
        line.glyphs.push({ ...glyph, column: glyph.x / advance });
    }
    for (const line of lines) {
        line.glyphs.sort((a, b) => a.x - b.x);
        line.text = line.glyphs.map(glyph => glyph.text).join('');
    }
    lines.sort((a, b) => a.y - b.y);
    return { viewport: [innerWidth, innerHeight, devicePixelRatio], clientWidth: document.documentElement.clientWidth, advance, origin, rootWidth: root.getBoundingClientRect().width, lines };
}


function captureInitialLetter(value, mode, hitPoints) {
    const paragraph = document.querySelector('p');
    if (!paragraph) throw new Error('Missing initial-letter paragraph.');
    const body = getComputedStyle(paragraph);
    const initial = getComputedStyle(paragraph, '::first-letter');
    const context = document.createElement('canvas').getContext('2d');
    const measure = text => {
        const metrics = context.measureText(text);
        return { advance: metrics.width, left: metrics.actualBoundingBoxLeft, right: metrics.actualBoundingBoxRight, inkAscent: metrics.actualBoundingBoxAscent, inkDescent: metrics.actualBoundingBoxDescent, fontAscent: metrics.fontBoundingBoxAscent, fontDescent: metrics.fontBoundingBoxDescent };
    };
    let initialText = '';
    for (const { segment } of new Intl.Segmenter('und', { granularity: 'grapheme' }).segment(paragraph.textContent.trimStart())) {
        initialText += segment;
        if (!/^\p{P}+$/u.test(segment)) break;
    }
    if (!initialText) throw new Error('Missing initial text.');
    context.font = body.font;
    const capMetrics = measure('H');
    const letterMetrics = measure(initialText);
    const size = Number.parseFloat(value) || 1;
    const capHeight = (size - 1) * Number.parseFloat(body.lineHeight) + capMetrics.inkAscent;
    const fittedSize = Number.parseFloat(body.fontSize) * capHeight / capMetrics.inkAscent;
    context.font = `${initial.fontStyle} ${initial.fontWeight} ${fittedSize}px ${initial.fontFamily}`;
    const fitted = { size: fittedSize, cap: measure('H'), letter: measure(initialText) };
    const bounds = paragraph.getBoundingClientRect();
    const bodyGlyphs = [];
    if (!['ruby', 'nested-large', 'linked-hit', 'linked-no-initial'].includes(mode)) {
        const walker = document.createTreeWalker(paragraph, NodeFilter.SHOW_TEXT);
        let skipped = initialText.length;
        for (let node; node = walker.nextNode();) {
            for (let index = 0; index < node.length; ++index) {
                const glyph = node.data[index];
                if (skipped > 0) { --skipped; continue; }
                if (/\s/u.test(glyph)) continue;
                if (glyph.charCodeAt(0) > 127) throw new Error('The body-origin fixtures require ASCII text.');
                const range = document.createRange();
                range.setStart(node, index);
                range.setEnd(node, index + 1);
                const rect = range.getBoundingClientRect();
                bodyGlyphs.push([glyph, rect.x, rect.y + capMetrics.fontAscent]);
            }
        }
    }
    const shapedRuns = {};
    if ('rtl' === body.direction) {
        const text = paragraph.textContent.trim().match(/\S+$/u)?.[0];
        if (text) {
            const probe = document.createElement('span');
            probe.style.cssText = `position:fixed;left:0;top:-10000px;display:inline-block;white-space:pre;width:max-content;margin:0;padding:0;border:0;font:${body.font};direction:rtl;unicode-bidi:isolate`;
            probe.textContent = text;
            document.body.append(probe);
            const origin = probe.getBoundingClientRect().x;
            shapedRuns[text] = [];
            for (let index = 0; index < text.length; ++index) {
                const range = document.createRange();
                range.setStart(probe.firstChild, index);
                range.setEnd(probe.firstChild, index + 1);
                const rect = range.getBoundingClientRect();
                shapedRuns[text].push([rect.x - origin, rect.width]);
            }
            probe.remove();
            const after = paragraph.getBoundingClientRect();
            if ([bounds.x, bounds.y, bounds.width, bounds.height].some((value, index) => value !== [after.x, after.y, after.width, after.height][index])) throw new Error('Font shaping probe changed document geometry.');
        }
    }
    return { viewport: [innerWidth, innerHeight, devicePixelRatio], clientWidth: document.documentElement.clientWidth, paragraph: [bounds.x, bounds.y, bounds.width, bounds.height], initialText, capMetrics, letterMetrics, fitted, ...(Array.isArray(hitPoints) ? { hitPoints: hitPoints.map(([x, y]) => { const element = document.elementFromPoint(x, y); return [x, y, element?.id || element?.localName]; }) } : {}), ...(!['ruby', 'nested-large', 'linked-hit', 'linked-no-initial'].includes(mode) ? { bodyGlyphs } : {}), ...('rtl' === body.direction ? { shapedRuns } : {}) };
}

function captureInline() {
    const rect = r => [r.x, r.y, r.width, r.height];
    const paragraph = document.getElementById('p');
    const span = document.getElementById('span');
    const style = getComputedStyle(span);
    const canvas = document.createElement('canvas');
    const context = canvas.getContext('2d');
    context.font = `${style.fontStyle} ${style.fontWeight} ${style.fontSize} ${style.fontFamily}`;
    const probe = context.measureText('Mg');
    const normal = document.createElement('span');
    normal.style.cssText = `position:absolute;left:0;top:0;display:inline-block;font:${style.fontStyle} ${style.fontWeight} ${style.fontSize} ${style.fontFamily};line-height:normal;white-space:pre`;
    normal.append(document.createTextNode('Mg'));
    const marker = document.createElement('i'); marker.style.cssText = 'display:inline-block;width:0;height:0;padding:0;border:0;vertical-align:baseline'; normal.append(marker);
    document.body.append(normal);
    const normalHeight = normal.getBoundingClientRect().height;
    const normalBaseline = marker.getBoundingClientRect().top - normal.getBoundingClientRect().top;
    normal.remove();

    const lineMarker = document.createElement('i');
    lineMarker.style.cssText = 'all:initial;display:inline-block;width:0;height:0;padding:0;border:0;margin:0;vertical-align:baseline;line-height:0;font-size:0';
    paragraph.prepend(lineMarker);
    const lineBaseline = lineMarker.getBoundingClientRect().top - paragraph.getBoundingClientRect().top;
    lineMarker.remove();

    const characters = [];
    const iterator = document.createTreeWalker(paragraph, NodeFilter.SHOW_TEXT);
    for (let node; node = iterator.nextNode();) {
        for (let i = 0; i < node.length; ++i) {
            const range = document.createRange();
            range.setStart(node, i); range.setEnd(node, i + 1);
            characters.push([node.data[i], ...rect(range.getBoundingClientRect())]);
        }
    }
    const shapedRuns = {};
    if (style.direction === 'rtl') {
        const source = paragraph.textContent;
        if (!/^[\x20-\x7e]+$/.test(source)) throw new Error('The recorded shaping calibration requires ASCII source.');
        const before = rect(paragraph.getBoundingClientRect());
        const lines = new Map();
        for (const [value, x, y, width] of characters) {
            if (width > 0) lines.set(y, (lines.get(y) ?? '') + value);
        }
        const runs = new Set([...source].map((value, start) => source.slice(start)));
        for (const value of lines.values()) if (value.trim()) runs.add(value.trim());
        for (const text of runs) {
            const probe = document.createElement('span');
            probe.style.cssText = `position:fixed;left:0;top:-10000px;display:inline-block;white-space:pre;width:max-content;margin:0;padding:0;border:0;font:${style.font};direction:rtl;unicode-bidi:isolate`;
            probe.textContent = text;
            document.body.append(probe);
            const bounds = probe.getBoundingClientRect();
            const glyphs = [];
            for (let index = 0; index < text.length; ++index) {
                const range = document.createRange();
                range.setStart(probe.firstChild, index); range.setEnd(probe.firstChild, index + 1);
                const glyph = range.getBoundingClientRect();
                glyphs.push([glyph.x - bounds.x, glyph.width]);
            }
            const carets = [];
            for (let index = 0; index <= text.length; ++index) {
                const range = document.createRange();
                range.setStart(probe.firstChild, index); range.collapse(true);
                carets.push(range.getBoundingClientRect().x - bounds.x);
            }
            shapedRuns[text] = { width: bounds.width, glyphs, carets };
            probe.remove();
        }
        if (JSON.stringify(before) !== JSON.stringify(rect(paragraph.getBoundingClientRect()))) throw new Error('Shaping probes changed document geometry.');
    }
    const targets = Object.fromEntries([...paragraph.querySelectorAll('[id]')].filter(element => element !== span).map(element => [element.id, [...element.getClientRects()].map(rect)]));
    const caretProbes = {};
    const glyphProbes = {};
    for (const element of paragraph.querySelectorAll('[data-direction-target]')) {
        const bounds = element.getBoundingClientRect();
        const offset = x => {
            const caret = document.caretRangeFromPoint(x, bounds.y + bounds.height / 2);
            if (!caret || !paragraph.contains(caret.startContainer)) throw new Error('Native caret probe escaped its paragraph.');
            const prefix = document.createRange();
            prefix.setStart(paragraph, 0); prefix.setEnd(caret.startContainer, caret.startOffset);
            return prefix.toString().length;
        };
        caretProbes[element.id] = { left: offset(bounds.x + bounds.width / 4), right: offset(bounds.x + bounds.width * 3 / 4) };
        const font = getComputedStyle(element);
        const prefix = document.createRange(); prefix.setStart(paragraph, 0); prefix.setEnd(element, 0);
        glyphProbes[element.id] = { paragraphText: paragraph.textContent, sourceStart: prefix.toString().length, text: element.textContent, font: `${font.fontStyle} ${font.fontWeight} ${font.fontSize} ${font.fontFamily}`, color: font.color, x: bounds.x, y: bounds.y, width: bounds.width, height: bounds.height, baseline: bounds.y + normalBaseline };

    }

    return { paragraph: rect(paragraph.getBoundingClientRect()), fragments: [...span.getClientRects()].map(rect), characters, ...(Object.keys(targets).length ? { targets } : {}), ...(Object.keys(caretProbes).length ? { caretProbes, glyphProbes } : {}), ...(style.direction === 'rtl' ? { shapedRuns } : {}),
        advance: context.measureText('0').width,
        font: {lineBaseline, ascent: probe.fontBoundingBoxAscent, descent: probe.fontBoundingBoxDescent, normalHeight, normalBaseline, size: parseFloat(style.fontSize), lineHeight: parseFloat(style.lineHeight)},
        decoration: {mode: style.boxDecorationBreak, left: style.paddingLeft, right: style.paddingRight, border: style.borderLeftWidth} };
}

async function compareGlyph(png, probe, clip, dpr) {
    const image = await createImageBitmap(await (await fetch('data:image/png;base64,' + png)).blob());
    const actual = document.createElement('canvas');
    actual.width = image.width; actual.height = image.height;
    const input = actual.getContext('2d', { alpha: false });
    input.drawImage(image, 0, 0);
    const pixels = input.getImageData(0, 0, image.width, image.height).data;
    const scores = {};
    for (const direction of ['ltr', 'rtl']) {
        const canvas = document.createElement('canvas');
        canvas.width = image.width; canvas.height = image.height;
        const context = canvas.getContext('2d', { alpha: false });
        context.scale(dpr, dpr);
        context.fillStyle = '#ffffff'; context.fillRect(0, 0, clip.width, clip.height);
        context.font = probe.font; context.fillStyle = probe.color;
        context.direction = direction; context.textAlign = 'left'; context.textBaseline = 'alphabetic';
        context.fillText(probe.text, probe.x - clip.x, probe.baseline - clip.y);
        const sample = context.getImageData(0, 0, image.width, image.height).data;
        let error = 0;
        for (let index = 0; index < pixels.length; index += 4) for (let channel = 0; channel < 3; ++channel) error += Math.abs(pixels[index + channel] - sample[index + channel]);
        scores[direction] = error;
    }
    return { scores, dimensions: [image.width, image.height] };
}

// Plays an animation scene with the document timeline frozen: time advances by adding the elapsed time to the current
// time of every animation that is not paused, events change an element's class, style or an attribute, insert HTML, call
// a method (showPopover(), showModal()...) or scroll, and each sample records computed values. Scroll-driven animations
// update at the next frames, which the frozen timeline still runs.
async function playAnimation(scene) {
    document.head.innerHTML = '<style>' + scene.css + '</style>';
    document.body.innerHTML = scene.html;
    const flush = () => { document.body.offsetWidth; return document.getAnimations(); };
    const start = document.timeline.currentTime;
    flush();
    const items = [...scene.events.map(event => [event.t, 0, event]), ...scene.samples.map(t => [t, 1, null])].sort((a, b) => a[0] - b[0] || a[1] - b[1]);
    let now = 0;
    const values = [];
    for (const [t, kind, event] of items) {
        if (t > now) {
            for (const animation of flush()) if (animation.playState !== 'paused' && animation.currentTime !== null && animation.timeline === document.timeline) animation.currentTime += t - now;
            now = t;
        }
        if (0 === kind) {
            const element = document.querySelector(event.sel);
            if (undefined !== event.cls) element.setAttribute('class', event.cls);
            if (undefined !== event.style) element.setAttribute('style', event.style);
            if (event.attr) null === event.attr[1] ? element.removeAttribute(event.attr[0]) : element.setAttribute(event.attr[0], event.attr[1]);
            if (undefined !== event.html) element.insertAdjacentHTML('beforeend', event.html);
            if (event.call) element[event.call]();
            if (event.scroll) element.scrollTo(event.scroll[0], event.scroll[1]);
            flush();
            continue;
        }
        flush();
        if (document.getAnimations().some(animation => animation.timeline !== document.timeline)) await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)));
        values.push(scene.targets.map(([selector, properties]) => { const style = getComputedStyle(document.querySelector(selector)); return Object.fromEntries(properties.map(property => [property, style.getPropertyValue(property)])); }));
    }
    if (document.timeline.currentTime !== start) throw new Error('The document timeline moved.');
    return values;
}

try {
    if (caretPath) {
        if (requestedFixtures.length) throw new Error('Caret and page fixtures must be regenerated separately.');
        const data = JSON.parse(await readFile(caretPath, 'utf8'));
        if (!Array.isArray(data.controls) || !data.controls.length || !Array.isArray(data.profiles) || !data.profiles.length || data.controls.some(tag => !['input', 'textarea'].includes(tag))) throw new Error('Missing or unsupported caret scenes.');
        const version = await command('Browser.getVersion');
        const { targetId } = await command('Target.createTarget', { url: 'about:blank' });
        const { sessionId } = await command('Target.attachToTarget', { targetId, flatten: true });
        await command('Page.enable', {}, sessionId);
        const { frameTree } = await command('Page.getFrameTree', {}, sessionId);
        const records = [];
        for (const viewport of data.profiles) {
            const [width, height, dpr] = viewport;
            for (const tag of data.controls) {
                await command('Emulation.setDeviceMetricsOverride', { width, height, deviceScaleFactor: dpr, mobile: false }, sessionId);
                const control = tag === 'input' ? '<input id="t">' : '<textarea id="t" wrap="off"></textarea>';
                await command('Page.setDocumentContent', { frameId: frameTree.frame.id, html: '<!doctype html><style>html,body{margin:0}input,textarea{box-sizing:content-box;width:calc(100vw - 20.25px);height:32px;font:16px/16px monospace;padding:0;border:0;margin:0;overflow:auto;scrollbar-width:none}</style>' + control }, sessionId);
                await command('Runtime.evaluate', { expression: `(() => { const input = document.getElementById('t'); input.value = 'abcdefghijklmnopq'; input.focus(); })()` }, sessionId);
                const states = [];
                for (const phase of ['initial', 'narrow', 'expanded']) {
                    const currentWidth = phase === 'narrow' ? 101 : width;
                    if (phase !== 'initial') await command('Emulation.setDeviceMetricsOverride', { width: currentWidth, height, deviceScaleFactor: dpr, mobile: false }, sessionId);
                    await command('Runtime.evaluate', { expression: 'new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)))', awaitPromise: true, returnByValue: true }, sessionId);
                    const response = await command('Runtime.evaluate', {
                        expression: `(() => {
                            const input = document.getElementById('t');
                            const rect = input.getBoundingClientRect();
                            return { phase: ${JSON.stringify(phase)}, viewport: [innerWidth, innerHeight, devicePixelRatio], width: rect.width, scroll: input.scrollLeft, selection: [input.selectionStart, input.selectionEnd], value: input.value, focused: document.activeElement === input };
                        })()`, returnByValue: true
                    }, sessionId);
                    if (response.exceptionDetails) throw new Error(JSON.stringify(response.exceptionDetails));
                    if (JSON.stringify(response.result.value.viewport) !== JSON.stringify([currentWidth, height, dpr])) throw new Error('Caret viewport mismatch.');
                    states.push(response.result.value);
                }
                records.push({ viewport, tag, states });
            }
        }
        data.records = records;
        data.chrome = version.product;
        await writeFile(caretPath, JSON.stringify(data, null, 2) + '\n');
        console.log(`Recorded ${records.length} caret context scenes`);
        await command('Target.closeTarget', { targetId });
    } else if (inputPath) {
        if (requestedFixtures.length) throw new Error('Input and page fixtures must be regenerated separately.');
        const data = JSON.parse(await readFile(inputPath, 'utf8'));
        if (!Array.isArray(data.types) || !data.types.length || !Array.isArray(data.profiles) || !data.profiles.length || data.types.some(type => !['text', 'search', 'tel', 'url', 'password'].includes(type))) throw new Error('Missing or unsupported input scenes.');
        const version = await command('Browser.getVersion');
        const { targetId } = await command('Target.createTarget', { url: 'about:blank' });
        const { sessionId } = await command('Target.attachToTarget', { targetId, flatten: true });
        await command('Page.enable', {}, sessionId);
        const { frameTree } = await command('Page.getFrameTree', {}, sessionId);
        const records = [];
        for (const viewport of data.profiles) {
            const [width, height, dpr] = viewport;
            await command('Emulation.setDeviceMetricsOverride', { width, height, deviceScaleFactor: dpr, mobile: false }, sessionId);
            for (const type of data.types) {
                await command('Page.setDocumentContent', { frameId: frameTree.frame.id, html: `<input id="t" type="${type}" value="abc">` }, sessionId);
                const response = await command('Runtime.evaluate', {
                    expression: `(() => {
                        const input = document.getElementById('t');
                        const initial = [input.selectionStart, input.selectionEnd];
                        input.focus();
                        const focused = [input.selectionStart, input.selectionEnd];
                        input.value = 'replacement';
                        const replaced = [input.selectionStart, input.selectionEnd];
                        return { viewport: [innerWidth, innerHeight, devicePixelRatio], type: ${JSON.stringify(type)}, initial, focused, replaced };
                    })()`, returnByValue: true
                }, sessionId);
                if (response.exceptionDetails) throw new Error(JSON.stringify(response.exceptionDetails));
                if (JSON.stringify(response.result.value.viewport) !== JSON.stringify(viewport)) throw new Error('Input viewport mismatch.');
                records.push(response.result.value);
            }
        }
        data.records = records;
        data.chrome = version.product;
        await writeFile(inputPath, JSON.stringify(data, null, 2) + '\n');
        console.log(`Recorded ${records.length} input selection scenes`);
        await command('Target.closeTarget', { targetId });
    } else if (commandPath) {
        if (requestedFixtures.length) throw new Error('Command and page fixtures must be regenerated separately.');
        const data = JSON.parse(await readFile(commandPath, 'utf8'));
        if (!Array.isArray(data.actions) || !data.actions.length || !Array.isArray(data.profiles) || !data.profiles.length || data.actions.some(action => !['none', 'stopPropagation', 'preventDefault'].includes(action))) throw new Error('Missing or unsupported command scenes.');
        const html = await readFile(resolve(dirname(commandPath), data.fixture), 'utf8');
        const version = await command('Browser.getVersion');
        const { targetId } = await command('Target.createTarget', { url: 'about:blank' });
        const { sessionId } = await command('Target.attachToTarget', { targetId, flatten: true });
        await command('Page.enable', {}, sessionId);
        const { frameTree } = await command('Page.getFrameTree', {}, sessionId);
        const records = [];
        for (const viewport of data.profiles) {
            const [width, height, dpr] = viewport;
            await command('Emulation.setDeviceMetricsOverride', { width, height, deviceScaleFactor: dpr, mobile: false }, sessionId);
            for (const action of data.actions) {
                await command('Page.setDocumentContent', { frameId: frameTree.frame.id, html: '<!doctype html>' + html }, sessionId);
                const response = await command('Runtime.evaluate', {
                    expression: `(() => {
                        const action = ${JSON.stringify(action)};
                        const events = [];
                        const dialog = document.getElementById('d');
                        dialog.addEventListener('command', event => {
                            if (action !== 'none') event[action]();
                            events.push({ type: event.type, command: event.command, source: event.source?.id, target: event.target.id, bubbles: event.bubbles, cancelable: event.cancelable, defaultPrevented: event.defaultPrevented });
                        });
                        document.getElementById('o').click();
                        return { viewport: [innerWidth, innerHeight, devicePixelRatio], action, events, open: dialog.open, modal: dialog.matches(':modal') };
                    })()`, returnByValue: true
                }, sessionId);
                if (response.exceptionDetails) throw new Error(JSON.stringify(response.exceptionDetails));
                if (JSON.stringify(response.result.value.viewport) !== JSON.stringify(viewport)) throw new Error('Command viewport mismatch.');
                records.push(response.result.value);
            }
        }
        data.records = records;
        data.chrome = version.product;
        await writeFile(commandPath, JSON.stringify(data, null, 2) + '\n');
        console.log(`Recorded ${records.length} command scenes`);
        await command('Target.closeTarget', { targetId });
    } else if (mediaPath) {
        if (requestedFixtures.length) throw new Error('Media and page fixtures must be regenerated separately.');
        const data = JSON.parse(await readFile(mediaPath, 'utf8'));
        if (!Array.isArray(data.queries) || !data.queries.length || !Array.isArray(data.profiles) || !data.profiles.length) throw new Error('Missing media scenes.');
        const version = await command('Browser.getVersion');
        const { targetId } = await command('Target.createTarget', { url: 'about:blank' });
        const { sessionId } = await command('Target.attachToTarget', { targetId, flatten: true });
        await command('Page.enable', {}, sessionId);
        const { frameTree } = await command('Page.getFrameTree', {}, sessionId);
        const style = data.queries.map((query, index) => `#q${index}{--matches:no}@media ${query}{#q${index}{--matches:yes}}`).join('');
        const body = data.queries.map((query, index) => `<p id="q${index}">X</p>`).join('');
        const cases = [];
        let initialFont = null;
        for (const profile of data.profiles) {
            const [width, height, dpr] = profile.viewport;
            await command('Emulation.setDeviceMetricsOverride', { width, height, deviceScaleFactor: dpr, mobile: false }, sessionId);
            await command('Emulation.setEmulatedMedia', { media: profile.type }, sessionId);
            await command('Page.setDocumentContent', { frameId: frameTree.frame.id, html: `<!doctype html><style>${style}</style>${body}` }, sessionId);
            const response = await command('Runtime.evaluate', {
                expression: `document.fonts.ready.then(() => {
                    const queries = ${JSON.stringify(data.queries)};
                    const font = getComputedStyle(document.documentElement);
                    const canvas = document.createElement('canvas');
                    const context = canvas.getContext('2d');
                    context.font = font.fontSize + ' ' + font.fontFamily;
                    return { viewport: [innerWidth, innerHeight, devicePixelRatio], font: { family: font.fontFamily, size: parseFloat(font.fontSize), zeroWidth: context.measureText('0').width }, matches: queries.map((query, index) => { const css = getComputedStyle(document.getElementById('q' + index)).getPropertyValue('--matches').trim() === 'yes'; if (css !== matchMedia(query).matches) throw new Error('Stylesheet and media evaluator disagree.'); return css; }) };
                })`, awaitPromise: true, returnByValue: true
            }, sessionId);
            if (response.exceptionDetails) throw new Error(JSON.stringify(response.exceptionDetails));
            const reference = response.result.value;
            if (JSON.stringify(reference.viewport) !== JSON.stringify(profile.viewport)) throw new Error('Media viewport mismatch.');
            initialFont ??= reference.font;
            if (JSON.stringify(initialFont) !== JSON.stringify(reference.font)) throw new Error('Initial font varies between profiles.');
            for (const [index, query] of data.queries.entries()) cases.push({ query, viewport: profile.viewport, type: profile.type, matches: reference.matches[index] });
        }
        data.cases = cases;
        data.chrome = version.product;
        data.initialFont = initialFont;
        await writeFile(mediaPath, JSON.stringify(data, null, 2) + '\n');
        console.log(`Recorded ${cases.length} media query scenes`);
        await command('Target.closeTarget', { targetId });
    } else if (initialPath) {
        if (requestedFixtures.length) throw new Error('Initial-letter and page fixtures must be regenerated separately.');
        const data = JSON.parse(await readFile(initialPath, 'utf8'));
        if (!Array.isArray(data.cases) || !data.cases.length) throw new Error('Missing initial-letter scenes.');
        const version = await command('Browser.getVersion');
        const { targetId } = await command('Target.createTarget', { url: 'about:blank' });
        const { sessionId } = await command('Target.attachToTarget', { targetId, flatten: true });
        await command('Page.enable', {}, sessionId);
        const { frameTree } = await command('Page.getFrameTree', {}, sessionId);
        for (const scene of data.cases) {
            const [width, height, dpr] = scene.viewport;
            await command('Emulation.setDeviceMetricsOverride', { width, height, deviceScaleFactor: dpr, mobile: false }, sessionId);
            await command('Page.setDocumentContent', { frameId: frameTree.frame.id, html: scene.html }, sessionId);
            const response = await command('Runtime.evaluate', { expression: `document.fonts.ready.then(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)))).then(() => (${captureInitialLetter.toString()})(${JSON.stringify(scene.value)}, ${JSON.stringify(scene.mode)}, ${JSON.stringify(scene.hitPoints)}))`, awaitPromise: true, returnByValue: true }, sessionId);
            if (response.exceptionDetails) throw new Error(JSON.stringify(response.exceptionDetails));
            const reference = response.result.value;
            if (reference.clientWidth !== width || JSON.stringify(reference.viewport) !== JSON.stringify(scene.viewport)) throw new Error('Initial-letter viewport mismatch.');
            const snapshot = await command('DOMSnapshot.captureSnapshot', { computedStyles: [] }, sessionId);
            const boxes = [];
            for (const document of snapshot.documents) {
                const rare = document.nodes.pseudoType || { index: [], value: [] };
                const types = new Map(rare.index.map((node, index) => [node, snapshot.strings[rare.value[index]]]));
                for (let index = 0; index < document.layout.nodeIndex.length; ++index) {
                    const node = document.layout.nodeIndex[index];
                    const text = snapshot.strings[document.layout.text[index]];
                    const pseudo = types.get(node);
                    if ('first-letter' === pseudo || reference.initialText === text) boxes.push({ node: snapshot.strings[document.nodes.nodeName[node]], pseudo: pseudo || null, text: text || '', bounds: document.layout.bounds[index] });
                }
            }
            Object.assign(scene, reference, { boxes });
        }
        data.chrome = version.product;
        await writeFile(initialPath, JSON.stringify(data, null, 2) + '\n');
        console.log(`Recorded ${data.cases.length} initial-letter scenes`);
        await command('Target.closeTarget', { targetId });
    } else if (geometryPath) {
        if (requestedFixtures.length) throw new Error('Geometry and page fixtures must be regenerated separately.');
        const data = JSON.parse(await readFile(geometryPath, 'utf8'));
        if (!Array.isArray(data.scenes) || !data.scenes.length) throw new Error('Missing geometry scenes.');
        if (geometryScenes.some(name => !data.scenes.some(scene => scene.name === name))) throw new Error('Unknown geometry scene.');
        const version = await command('Browser.getVersion');
        if (geometryScenes.length && data.chrome !== version.product) throw new Error(`The other scenes were recorded with ${data.chrome}: record them all again.`);
        // The measurements of every case, kept once: a text measured in several cases has the same measurement in each,
        // the em box of its fonts added in the cases that ask for it
        const metrics = geometryScenes.length ? data.metrics : {};
        const runs = new Map(Object.entries(geometryScenes.length ? data.runs : {}).map(([key, advances]) => [key, new Map(advances.map(([previous, text, next, width]) => [JSON.stringify([previous, text, next]), width]))]));
        const share = (key, text, measurement) => {
            const known = (metrics[key] ||= {})[text];
            if (known && known.some((value, index) => index < measurement.length && value !== measurement[index])) throw new Error(`Chrome measured ${JSON.stringify(text)} in ${key} as ${measurement} and ${known}: record all scenes again.`);
            if (!known || known.length < measurement.length) metrics[key][text] = measurement;
        };
        const shareRun = (key, previous, text, next, width) => {
            const advances = runs.get(key) ?? runs.set(key, new Map()).get(key);
            const triple = JSON.stringify([previous, text, next]);
            if (advances.has(triple) && advances.get(triple) !== width) throw new Error(`Chrome measured ${triple} in ${key} as ${width} and ${advances.get(triple)}: record all scenes again.`);
            advances.set(triple, width);
        };
        const kept = geometryScenes.length ? data.cases.filter(item => !geometryScenes.includes(item.name)) : [];
        const { targetId } = await command('Target.createTarget', { url: 'about:blank' });
        const { sessionId } = await command('Target.attachToTarget', { targetId, flatten: true });
        await command('Page.enable', {}, sessionId);
        await command('Emulation.setEmulatedMedia', { media: 'screen', features: [{ name: 'prefers-color-scheme', value: 'light' }, { name: 'prefers-reduced-motion', value: 'reduce' }] }, sessionId);
        const { frameTree } = await command('Page.getFrameTree', {}, sessionId);
        data.cases = [];
        for (const profile of settings.profiles) {
            await command('Emulation.setDeviceMetricsOverride', { width: profile.width, height: profile.height, deviceScaleFactor: profile.dpr, mobile: false }, sessionId);
            await command('Page.setDocumentContent', { frameId: frameTree.frame.id, html: '<!doctype html><title>Browser defaults</title><body>' }, sessionId);
            const defaults = await command('Runtime.evaluate', { expression: `(() => { const style = getComputedStyle(document.documentElement); const probe = document.createElement('span'); probe.style.cssText = 'position:fixed;left:-10000px;top:0;display:inline-block;white-space:pre;line-height:normal'; probe.textContent = 'M'; document.body.append(probe); const height = probe.getBoundingClientRect().height; probe.remove(); return { family: style.fontFamily, size: Number.parseFloat(style.fontSize), weight: Number.parseInt(style.fontWeight), direction: style.direction, style: style.fontStyle, normalLineHeight: height }; })()`, returnByValue: true }, sessionId);
            for (const scene of data.scenes) {
                if (geometryScenes.length && !geometryScenes.includes(scene.name)) continue;
                await command('Page.setDocumentContent', { frameId: frameTree.frame.id, html: scene.html }, sessionId);
                await command('Runtime.evaluate', { expression: 'delete window.hrGeneratedTexts' }, sessionId);
                if (scene.generated) await recordGeneratedTexts(sessionId);
                const response = await command('Runtime.evaluate', { expression: `document.fonts.ready.then(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)))).then(() => (${captureGeometry.toString()})())`, awaitPromise: true, returnByValue: true }, sessionId);
                if (response.exceptionDetails) throw new Error(JSON.stringify(response.exceptionDetails));
                const reference = response.result.value;
                if (reference.clientWidth !== profile.width || reference.viewport[2] !== profile.dpr) throw new Error('Geometry viewport mismatch.');
                // A scene with markers also records the border box of the ::marker of every element with an id, which
                // Element.getClientRects() leaves out, as "<id>::marker"
                if (scene.markers) {
                    const origin = (await command('Runtime.evaluate', { expression: `(() => { const rect = (document.getElementById('root') || document.documentElement).getBoundingClientRect(); return [rect.x, rect.y]; })()`, returnByValue: true }, sessionId)).result.value;
                    const { root } = await command('DOM.getDocument', { depth: -1, pierce: true }, sessionId);
                    const nodes = [root];
                    while (nodes.length) {
                        const node = nodes.pop();
                        const id = (node.attributes || []).reduce((found, value, index, list) => index % 2 === 0 && value === 'id' ? list[index + 1] : found, null);
                        for (const pseudo of node.pseudoElements || []) {
                            if (pseudo.pseudoType !== 'marker' || null === id) continue;
                            const quad = (await command('DOM.getBoxModel', { nodeId: pseudo.nodeId }, sessionId)).model.border;
                            reference.boxes[`${id}::marker`] = [[quad[0] - origin[0], quad[1] - origin[1], quad[2] - quad[0], quad[5] - quad[1]]];
                        }
                        nodes.push(...(node.children || []));
                    }
                }
                for (const [key, texts] of Object.entries(reference.metrics)) {
                    for (const [text, measurement] of Object.entries(texts)) share(key, text, measurement);
                }
                for (const [key, advances] of Object.entries(reference.runs)) {
                    for (const [previous, text, next, width] of advances) shareRun(key, previous, text, next, width);
                }
                // Measured by RecordedTextMeasurer in runs, and with the em box of their fonts, only where the case was
                data.cases.push({ name: scene.name, profile: profile.id, viewport: [profile.width, profile.height, profile.dpr], defaultFont: defaults.result.value, boxes: reference.boxes, normalMetrics: reference.normalMetrics, ...(Object.values(reference.runs).some(advances => advances.length) ? { runs: true } : {}), ...(reference.emBoxes ? { emBoxes: true } : {}), ...(Object.keys(reference.advances).length ? { advances: reference.advances } : {}) });
            }
        }
        // The cases in the order of the profiles and scenes, those recorded again in their place
        const order = item => settings.profiles.findIndex(profile => profile.id === item.profile) * data.scenes.length + data.scenes.findIndex(scene => scene.name === item.name);
        data.cases = [...kept, ...data.cases].sort((a, b) => order(a) - order(b));
        data.chrome = version.product;
        data.metrics = metrics;
        data.runs = Object.fromEntries([...runs].map(([key, advances]) => [key, [...advances].map(([triple, width]) => [...JSON.parse(triple), width])]));
        await writeFile(geometryPath, geometryJson(data));
        console.log(`Recorded ${geometryScenes.length || data.scenes.length} geometry scenes across ${settings.profiles.length} profiles`);
        await command('Target.closeTarget', { targetId });
    } else if (animationPath) {
        if (requestedFixtures.length) throw new Error('Animation and page fixtures must be regenerated separately.');
        const data = JSON.parse(await readFile(animationPath, 'utf8'));
        if (!Array.isArray(data.scenes) || !data.scenes.length) throw new Error('Missing animation scenes.');
        const version = await command('Browser.getVersion');
        const records = {};
        for (const profile of settings.profiles) {
            for (const scene of data.scenes) {
                // A new page per scene: its timeline starts frozen, before the scene's style sheet exists
                const { targetId } = await command('Target.createTarget', { url: 'about:blank' });
                const { sessionId } = await command('Target.attachToTarget', { targetId, flatten: true });
                await command('Animation.enable', {}, sessionId);
                await command('Animation.setPlaybackRate', { playbackRate: 0 }, sessionId);
                await command('Emulation.setDeviceMetricsOverride', { width: profile.width, height: profile.height, deviceScaleFactor: profile.dpr, mobile: false }, sessionId);
                const response = await command('Runtime.evaluate', { expression: `(${playAnimation.toString()})(${JSON.stringify(scene)})`, returnByValue: true, awaitPromise: true }, sessionId);
                await command('Target.closeTarget', { targetId });
                if (response.exceptionDetails) throw new Error(JSON.stringify({ scene: scene.name, details: response.exceptionDetails }));
                const values = response.result.value;
                if (scene.name in records && JSON.stringify(records[scene.name]) !== JSON.stringify(values)) throw new Error(`Animation scene "${scene.name}" differs across viewport profiles: ${JSON.stringify(records[scene.name])} ${JSON.stringify(values)}`);
                records[scene.name] = values;
            }
        }
        data.chrome = version.product;
        data.records = records;
        const { scenes, records: recorded, ...rest } = data;
        await writeFile(animationPath, JSON.stringify(rest, null, 1).replace(/\n}$/, `,\n "scenes": [\n${scenes.map(item => '  ' + JSON.stringify(item)).join(',\n')}\n ],\n "records": {\n${Object.entries(recorded).map(([name, values]) => '  ' + JSON.stringify(name) + ': ' + JSON.stringify(values)).join(',\n')}\n }\n}`) + '\n');
        console.log(`Recorded ${data.scenes.length} animation scenes across ${settings.profiles.length} profiles`);
    } else if (columnPath) {
        if (requestedFixtures.length) throw new Error('Column and page fixtures must be regenerated separately.');
        const data = JSON.parse(await readFile(columnPath, 'utf8'));
        if (!Array.isArray(data.cases) || !data.cases.length) throw new Error('Missing column scenes.');
        const version = await command('Browser.getVersion');
        const { targetId } = await command('Target.createTarget', { url: 'about:blank' });
        const { sessionId } = await command('Target.attachToTarget', { targetId, flatten: true });
        await command('Page.enable', {}, sessionId);
        const { frameTree } = await command('Page.getFrameTree', {}, sessionId);
        const groups = new Map();
        for (const scene of data.cases) {
            const [width, height, dpr] = scene.viewport;
            await command('Emulation.setDeviceMetricsOverride', { width, height, deviceScaleFactor: dpr, mobile: false }, sessionId);
            await command('Page.setDocumentContent', { frameId: frameTree.frame.id, html: scene.html }, sessionId);
            const response = await command('Runtime.evaluate', { expression: `document.fonts.ready.then(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)))).then(() => (${captureColumnBoxes.toString()})())`, awaitPromise: true, returnByValue: true }, sessionId);
            if (response.exceptionDetails) throw new Error(JSON.stringify(response.exceptionDetails));
            const reference = response.result.value;
            if (reference.clientWidth !== width || JSON.stringify(reference.viewport) !== JSON.stringify(scene.viewport)) throw new Error('Column viewport mismatch.');
            delete reference.viewport;
            Object.assign(scene, reference);
            const geometry = JSON.stringify(reference.boxes);
            if (groups.has(scene.name) && groups.get(scene.name) !== geometry) throw new Error('Column geometry differs across viewport profiles.');
            groups.set(scene.name, geometry);
        }
        data.chrome = version.product;
        await writeFile(columnPath, JSON.stringify(data, null, 2) + '\n');
        console.log(`Recorded ${data.cases.length} column scenes`);
        await command('Target.closeTarget', { targetId });
    } else if (floatPath) {
        if (requestedFixtures.length) throw new Error('Float and page fixtures must be regenerated separately.');
        const data = JSON.parse(await readFile(floatPath, 'utf8'));
        if (!Array.isArray(data.cases) || !data.cases.length) throw new Error('Missing float scenes.');
        const version = await command('Browser.getVersion');
        const { targetId } = await command('Target.createTarget', { url: 'about:blank' });
        const { sessionId } = await command('Target.attachToTarget', { targetId, flatten: true });
        await command('Page.enable', {}, sessionId);
        const { frameTree } = await command('Page.getFrameTree', {}, sessionId);
        const groups = new Map();
        for (const scene of data.cases) {
            const [width, height, dpr] = scene.viewport;
            await command('Emulation.setDeviceMetricsOverride', { width, height, deviceScaleFactor: dpr, mobile: false }, sessionId);
            await command('Page.setDocumentContent', { frameId: frameTree.frame.id, html: scene.html }, sessionId);
            const response = await command('Runtime.evaluate', { expression: `document.fonts.ready.then(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)))).then(() => (${captureFloatWrapping.toString()})())`, awaitPromise: true, returnByValue: true }, sessionId);
            if (response.exceptionDetails) throw new Error(JSON.stringify(response.exceptionDetails));
            const reference = response.result.value;
            if (reference.clientWidth !== width || JSON.stringify(reference.viewport) !== JSON.stringify(scene.viewport)) throw new Error('Float viewport mismatch.');
            const snapshot = await command('DOMSnapshot.captureSnapshot', { computedStyles: [] }, sessionId);
            const markers = [];
            for (const document of snapshot.documents) {
                const pseudos = document.nodes.pseudoType || { index: [], value: [] };
                for (let index = 0; index < pseudos.index.length; ++index) {
                    if (snapshot.strings[pseudos.value[index]] !== 'marker') continue;
                    const layout = document.layout.nodeIndex.indexOf(pseudos.index[index]);
                    if (layout >= 0) markers.push(document.layout.bounds[layout]);
                }
            }
            Object.assign(scene, reference, { markers });
            const geometry = JSON.stringify([reference.advance, reference.origin, reference.rootWidth, reference.lines, markers]);
            if (groups.has(scene.name) && groups.get(scene.name) !== geometry) throw new Error('Float geometry differs across viewport profiles.');
            groups.set(scene.name, geometry);
        }
        data.chrome = version.product;
        await writeFile(floatPath, JSON.stringify(data, null, 2) + '\n');
        console.log(`Recorded ${data.cases.length} float scenes`);
        await command('Target.closeTarget', { targetId });
    } else if (marqueePath) {
        if (requestedFixtures.length) throw new Error('Marquee and page fixtures must be regenerated separately.');
        const data = JSON.parse(await readFile(marqueePath, 'utf8'));
        if (!Array.isArray(data.cases) || !data.cases.length) throw new Error('Missing marquee scenes.');
        const version = await command('Browser.getVersion');
        const { targetId } = await command('Target.createTarget', { url: 'about:blank' });
        const { sessionId } = await command('Target.attachToTarget', { targetId, flatten: true });
        await command('Page.enable', {}, sessionId);
        await command('Animation.enable', {}, sessionId);
        await command('Animation.setPlaybackRate', { playbackRate: 0 }, sessionId);
        for (const scene of data.cases) {
            const [width, height, dpr] = scene.viewport;
            await command('Emulation.setDeviceMetricsOverride', { width, height, deviceScaleFactor: dpr, mobile: false }, sessionId);
            const initialized = await command('Runtime.evaluate', { expression: `(${prepareMarquee.toString()})(${JSON.stringify(scene.html)})`, awaitPromise: true, returnByValue: true }, sessionId);
            if (initialized.exceptionDetails) throw new Error(JSON.stringify(initialized.exceptionDetails));
            const profile = initialized.result.value;
            if (profile.clientWidth !== width || JSON.stringify(profile.viewport) !== JSON.stringify(scene.viewport)) throw new Error('Marquee viewport mismatch.');
            delete profile.clientWidth;
            const { root } = await command('DOM.getDocument', { depth: -1, pierce: true }, sessionId);
            const nodes = [root];
            let host;
            while (nodes.length) {
                const node = nodes.pop();
                if (node.nodeName === 'MARQUEE' && node.attributes?.some((name, index) => index % 2 === 0 && name === 'id' && node.attributes[index + 1] === 'm')) host = node;
                nodes.push(...(node.children || []));
            }
            const shadow = host?.shadowRoots?.find(node => node.shadowRootType === 'user-agent');
            const mover = shadow?.children?.find(node => node.nodeName === 'DIV');
            if (!mover) throw new Error('Missing native marquee content container.');
            const remote = await command('DOM.resolveNode', { nodeId: mover.nodeId }, sessionId);
            const mode = Object.hasOwn(scene, 'dimensions') ? 'dimensions' : (Object.hasOwn(scene, 'sequence') ? 'finite' : (Object.hasOwn(scene, 'rect') ? 'static' : 'motion'));
            const measured = await command('Runtime.callFunctionOn', { objectId: remote.object.objectId, functionDeclaration: captureMarquee.toString(), arguments: [{ value: mode }, { value: scene.contentSelector || null }], awaitPromise: true, returnByValue: true }, sessionId);
            if (measured.exceptionDetails) throw new Error(JSON.stringify({ viewport: scene.viewport, html: scene.html, details: measured.exceptionDetails }));
            Object.assign(scene, profile, measured.result.value);
            delete scene.metricSource;
        }
        data.version = version;
        await writeFile(marqueePath, JSON.stringify(data, null, 2) + '\n');
        console.log(`Recorded ${data.cases.length} marquee scenes`);
        await command('Target.closeTarget', { targetId });
    } else if (markerPath) {
        if (requestedFixtures.length) throw new Error('Marker and page fixtures must be regenerated separately.');
        const data = JSON.parse(await readFile(markerPath, 'utf8'));
        const version = await command('Browser.getVersion');
        const { targetId } = await command('Target.createTarget', { url: 'about:blank' });
        const { sessionId } = await command('Target.attachToTarget', { targetId, flatten: true });
        await command('Page.enable', {}, sessionId);
        for (const scene of data.cases) {
            const [width, height, dpr] = scene.viewport;
            await command('Emulation.setDeviceMetricsOverride', { width, height, deviceScaleFactor: dpr, mobile: false }, sessionId);
            const response = await command('Runtime.evaluate', { expression: `(() => { document.head.innerHTML = ''; document.body.innerHTML = ${JSON.stringify(scene.html)}; const item = document.getElementById('item'); const range = document.createRange(); const node = [...item.childNodes].find(child => child.nodeType === Node.TEXT_NODE && child.textContent.trim()); range.setStart(node, 0); range.setEnd(node, 2); const bounds = item.getBoundingClientRect(); const text = range.getBoundingClientRect(); const canvas = document.createElement('canvas'); const context = canvas.getContext('2d'); context.font = getComputedStyle(item).font; return { viewport: [innerWidth, innerHeight, devicePixelRatio], item: [bounds.x, bounds.y, bounds.width, bounds.height], text: [text.x, text.y, text.width, text.height], advance: context.measureText('0').width }; })()`, returnByValue: true }, sessionId);
            if (response.exceptionDetails) throw new Error(JSON.stringify(response.exceptionDetails));
            const reference = response.result.value;
            const viewport = await command('Runtime.evaluate', { expression: 'document.documentElement.clientWidth', returnByValue: true }, sessionId);
            if (viewport.result.value !== width || JSON.stringify(reference.viewport) !== JSON.stringify(scene.viewport)) throw new Error('Marker viewport mismatch.');
            const { root } = await command('DOM.getDocument', { depth: -1, pierce: true }, sessionId);
            const nodes = [root];
            let marker;
            while (nodes.length) {
                const node = nodes.pop();
                if (node.pseudoType === 'marker') marker = node;
                nodes.push(...(node.children || []), ...(node.pseudoElements || []));
            }
            if (!marker) throw new Error('Missing marker box.');
            const quad = (await command('DOM.getBoxModel', { nodeId: marker.nodeId }, sessionId)).model.content;
            scene.viewport = reference.viewport;
            scene.item = reference.item;
            scene.text = reference.text;
            scene.advance = reference.advance;
            scene.marker = [quad[0], quad[1], quad[2] - quad[0], quad[5] - quad[1]];
        }
        data.chrome = version.product;
        await writeFile(markerPath, JSON.stringify(data, null, 2) + '\n');
        console.log(`Recorded ${data.cases.length} marker scenes`);
        await command('Target.closeTarget', { targetId });
    } else if (selectPath) {
        if (requestedFixtures.length) throw new Error('Select markup and page fixtures must be regenerated separately.');
        const data = JSON.parse(await readFile(selectPath, 'utf8'));
        const version = await command('Browser.getVersion');
        const { targetId } = await command('Target.createTarget', { url: 'about:blank' });
        const { sessionId } = await command('Target.attachToTarget', { targetId, flatten: true });
        await command('Page.enable', {}, sessionId);
        const { frameTree } = await command('Page.getFrameTree', {}, sessionId);
        const records = [];
        for (const viewport of data.profiles) {
            const [width, height, dpr] = viewport;
            await command('Emulation.setDeviceMetricsOverride', { width, height, deviceScaleFactor: dpr, mobile: false }, sessionId);
            for (const scene of data.scenes) {
                await command('Page.setDocumentContent', { frameId: frameTree.frame.id, html: scene.html }, sessionId);
                const response = await command('Runtime.evaluate', {
                    expression: `(() => {
                        const host = document.querySelector('x-host');
                        const root = host?.shadowRoot ?? document;
                        return { viewport: [innerWidth, innerHeight, devicePixelRatio], selects: [...root.querySelectorAll('select')].map(select => ({ id: select.id, options: [...select.querySelectorAll('option')].map(option => ({ text: option.textContent, html: option.innerHTML, bold: option.querySelector('b')?.textContent ?? null, italic: option.querySelector('i')?.textContent ?? null })) })), title: document.title, style: document.querySelector('style')?.textContent ?? null, script: document.querySelector('script')?.textContent ?? null, attribute: document.querySelector('div')?.getAttribute('title') ?? null, textarea: document.querySelector('textarea')?.textContent ?? null, shadow: !!host?.shadowRoot };
                    })()`, returnByValue: true
                }, sessionId);
                if (response.exceptionDetails) throw new Error(JSON.stringify(response.exceptionDetails));
                if (JSON.stringify(response.result.value.viewport) !== JSON.stringify(viewport)) throw new Error('Select markup viewport mismatch.');
                records.push({ name: scene.name, ...response.result.value });
            }
        }
        data.records = records;
        data.chrome = version.product;
        await writeFile(selectPath, JSON.stringify(data, null, 2) + '\n');
        console.log(`Recorded ${records.length} select markup scenes`);
        await command('Target.closeTarget', { targetId });
    } else if (containmentPath) {
        if (requestedFixtures.length) throw new Error('Paint containment and page fixtures must be regenerated separately.');
        const data = JSON.parse(await readFile(containmentPath, 'utf8'));
        const version = await command('Browser.getVersion');
        const { targetId } = await command('Target.createTarget', { url: 'about:blank' });
        const { sessionId } = await command('Target.attachToTarget', { targetId, flatten: true });
        await command('Page.enable', {}, sessionId);
        const { frameTree } = await command('Page.getFrameTree', {}, sessionId);
        const records = [];
        for (const viewport of data.profiles) {
            const [width, height, dpr] = viewport;
            await command('Emulation.setDeviceMetricsOverride', { width, height, deviceScaleFactor: dpr, mobile: false }, sessionId);
            for (const scene of data.scenes) {
                await command('Page.setDocumentContent', { frameId: frameTree.frame.id, html: scene.html }, sessionId);
                if (data.waitForImages) {
                    const decoded = await command('Runtime.evaluate', { expression: 'Promise.all([...document.images].map(image => image.decode()))', awaitPromise: true, returnByValue: true }, sessionId);
                    if (decoded.exceptionDetails) throw new Error(JSON.stringify(decoded.exceptionDetails));
                }
                const measured = await command('Runtime.evaluate', {
                    expression: `(() => { const r = document.getElementById('host').getBoundingClientRect(); return { viewport: [innerWidth, innerHeight, devicePixelRatio], bounds: [r.x, r.y, r.width, r.height], hits: ${JSON.stringify(data.points)}.map(([x,y]) => { const target = document.elementFromPoint(x,y); return target?.id || target?.localName; }) }; })()`, returnByValue: true
                }, sessionId);
                if (measured.exceptionDetails) throw new Error(JSON.stringify(measured.exceptionDetails));
                if (JSON.stringify(measured.result.value.viewport) !== JSON.stringify(viewport)) throw new Error('Containment viewport mismatch.');
                const screenshot = await command('Page.captureScreenshot', { format: 'png', captureBeyondViewport: false, fromSurface: true }, sessionId);
                const sampled = await command('Runtime.evaluate', {
                    expression: `(async () => { const image = await createImageBitmap(await (await fetch('data:image/png;base64,${screenshot.data}')).blob()); const canvas = new OffscreenCanvas(image.width, image.height); const context = canvas.getContext('2d'); context.drawImage(image,0,0); return ${JSON.stringify(data.points)}.map(([x,y]) => [...context.getImageData(Math.floor(x*devicePixelRatio),Math.floor(y*devicePixelRatio),1,1).data]); })()`, awaitPromise: true, returnByValue: true
                }, sessionId);
                if (sampled.exceptionDetails) throw new Error(JSON.stringify(sampled.exceptionDetails));
                records.push({ name: scene.name, ...measured.result.value, pixels: sampled.result.value });
            }
        }
        data.records = records;
        data.chrome = version.product;
        await writeFile(containmentPath, JSON.stringify(data, null, 2) + '\n');
        console.log(`Recorded ${records.length} paint containment scenes`);
        await command('Target.closeTarget', { targetId });
    } else if (borderPath) {
        if (requestedFixtures.length) throw new Error('Border and page fixtures must be regenerated separately.');
        const data = JSON.parse(await readFile(borderPath, 'utf8'));
        const version = await command('Browser.getVersion');
        const { targetId } = await command('Target.createTarget', { url: 'about:blank' });
        const { sessionId } = await command('Target.attachToTarget', { targetId, flatten: true });
        await command('Page.enable', {}, sessionId);
        const { frameTree } = await command('Page.getFrameTree', {}, sessionId);
        const records = [];
        for (const viewport of data.profiles) {
            const [width, height, dpr] = viewport;
            await command('Emulation.setDeviceMetricsOverride', { width, height, deviceScaleFactor: dpr, mobile: false }, sessionId);
            for (const scene of data.scenes) {
                await command('Page.setDocumentContent', { frameId: frameTree.frame.id, html: scene.html }, sessionId);
                const response = await command('Runtime.evaluate', {
                    expression: `(async () => {
                        const target = document.querySelector(${JSON.stringify(scene.selector)});
                        getComputedStyle(target, ${JSON.stringify(scene.pseudo ?? null)}).color;
                        ${scene.animationTime == null ? '' : `for (const animation of document.getAnimations()) { animation.pause(); animation.currentTime = ${JSON.stringify(scene.animationTime)}; }`}
                        ${scene.scroll == null ? '' : `const scroller = document.querySelector(${JSON.stringify(scene.scroll.selector)}); scroller.scrollTop = ${JSON.stringify(scene.scroll.top)}; await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)));`}
                        const style = getComputedStyle(target, ${JSON.stringify(scene.pseudo ?? null)});
                        const rect = target.getBoundingClientRect();
                        return { viewport: [innerWidth, innerHeight, devicePixelRatio], styles: Object.fromEntries(${JSON.stringify(data.properties)}.map(property => [property, style.getPropertyValue(property)])), height: rect.height, width: rect.width${scene.animationTime == null ? '' : ', animationCount: document.getAnimations().length'} };
                    })()`, awaitPromise: true, returnByValue: true
                }, sessionId);
                if (response.exceptionDetails) throw new Error(JSON.stringify(response.exceptionDetails));
                if (JSON.stringify(response.result.value.viewport) !== JSON.stringify(viewport)) throw new Error('Border viewport mismatch.');
                records.push({ name: scene.name, ...response.result.value });
            }
        }
        data.records = records;
        data.chrome = version.product;
        await writeFile(borderPath, JSON.stringify(data, null, 2) + '\n');
        console.log(`Recorded ${records.length} border scenes`);
        await command('Target.closeTarget', { targetId });
    } else if (gridPath || inlineAlignmentPath || inlineDecorationPath) {
        const path = inlineDecorationPath ?? inlineAlignmentPath ?? gridPath;
        const kind = inlineDecorationPath ? 'inline decoration' : inlineAlignmentPath ? 'inline alignment' : 'Grid';
        if (requestedFixtures.length) throw new Error(`${kind} and page fixtures must be regenerated separately.`);
        const data = JSON.parse(await readFile(path, 'utf8'));
        const version = await command('Browser.getVersion');
        const { targetId } = await command('Target.createTarget', { url: 'about:blank' });
        const { sessionId } = await command('Target.attachToTarget', { targetId, flatten: true });
        await command('Page.enable', {}, sessionId);
        const measured = new Map();
        const glyphProofs = [];
        for (const [width, height] of data.viewports) {
            for (const dpr of data.devicePixelRatios) {
                await command('Emulation.setDeviceMetricsOverride', { width, height, deviceScaleFactor: dpr, mobile: false }, sessionId);
                for (const scene of data.cases) {
                    const html = scene.html.replace('<!doctype html>', '<!doctype html><meta name="viewport" content="width=device-width,initial-scale=1">');
                    const url = 'data:text/html;charset=utf-8,' + encodeURIComponent(html);
                    await command('Page.navigate', { url }, sessionId);
                    let rects;
                    for (let retry = 0; retry < 100; ++retry) {
                        const expression = inlineDecorationPath ? `(() => { if (location.href !== ${JSON.stringify(url)} || document.readyState !== 'complete' || !document.getElementById('span')) return null; if (innerWidth !== ${width} || innerHeight !== ${height} || devicePixelRatio !== ${dpr}) throw new Error('Viewport mismatch'); return (${captureInline.toString()})(); })()` : inlineAlignmentPath ? `(() => { if (location.href !== ${JSON.stringify(url)} || document.readyState !== 'complete' || !document.getElementById('p') || !document.getElementById('span') || document.fonts.status !== 'loaded') return null; if (innerWidth !== ${width} || innerHeight !== ${height} || document.documentElement.clientWidth !== ${width} || devicePixelRatio !== ${dpr}) throw new Error('Inline alignment viewport mismatch'); const p = document.getElementById('p'); const span = document.getElementById('span'); const rect = r => [r.x, r.y, r.width, r.height]; const context = document.createElement('canvas').getContext('2d'); const style = getComputedStyle(span); context.font = style.fontStyle + ' ' + style.fontWeight + ' ' + style.fontSize + ' ' + style.fontFamily; return { paragraph: rect(p.getBoundingClientRect()), fragments: [...span.getClientRects()].map(rect), advance: context.measureText('0').width }; })()` : `(() => { if (location.href !== ${JSON.stringify(url)} || document.readyState !== 'complete' || !document.querySelector(${JSON.stringify(scene.followingText ?? '#item')})) return null; if (innerWidth !== ${width} || innerHeight !== ${height} || document.documentElement.clientWidth !== ${width} || devicePixelRatio !== ${dpr}) throw new Error('Grid viewport mismatch: ' + JSON.stringify([innerWidth, innerHeight, document.documentElement.clientWidth, devicePixelRatio])); const following = ${JSON.stringify(scene.followingText ?? null)}; const nodes = following ? [document.querySelector(following), document.querySelector(following).nextSibling] : ['ref', 'item'].map(id => document.getElementById(id)); return nodes.map(node => { let r; if (node.nodeType === Node.TEXT_NODE) { const range = document.createRange(); range.selectNodeContents(node); r = range.getBoundingClientRect(); } else { r = node.getBoundingClientRect(); } return [r.x, r.y, r.width, r.height]; }); })()`;
                        const response = await command('Runtime.evaluate', { expression, returnByValue: true }, sessionId);
                        if (response.exceptionDetails) throw new Error(JSON.stringify(response.exceptionDetails));
                        rects = response.result.value;
                        if (rects) break;
                        await new Promise(resolve => setTimeout(resolve, 20));
                    }
                    if (!rects) throw new Error(`${kind} scene did not load: ${scene.name}`);
                    if (rects.glyphProbes) {
                        rects.paintDirections = {};
                        for (const [id, probe] of Object.entries(rects.glyphProbes)) {
                            const clip = { x: Math.floor(probe.x), y: Math.floor(probe.y), width: Math.ceil(probe.x + probe.width) - Math.floor(probe.x), height: Math.ceil(probe.y + probe.height) - Math.floor(probe.y), scale: 1 };
                            const png = (await command('Page.captureScreenshot', { format: 'png', captureBeyondViewport: false, clip }, sessionId)).data;
                            const response = await command('Runtime.evaluate', { expression: `(${compareGlyph.toString()})(${JSON.stringify(png)}, ${JSON.stringify(probe)}, ${JSON.stringify(clip)}, ${dpr})`, awaitPromise: true, returnByValue: true }, sessionId);
                            if (response.exceptionDetails) throw new Error(JSON.stringify(response.exceptionDetails));
                            const result = response.result.value;
                            const direction = result.scores.ltr < result.scores.rtl ? 'ltr' : 'rtl';
                            if (result.scores.ltr === result.scores.rtl) throw new Error('Glyph orientation controls are indistinguishable.');
                            const opposite = direction === 'ltr' ? 'rtl' : 'ltr';
                            if (result.dimensions[0] !== clip.width * dpr || result.dimensions[1] !== clip.height * dpr) throw new Error('Glyph screenshot DPR mismatch.');
                            if (result.scores[direction] * 4 >= result.scores[opposite]) throw new Error('Glyph orientation comparison is ambiguous.');
                            if (!/^[\x20-\x7e]$/.test(probe.text)) throw new Error('The orientation fixture requires a single ASCII glyph.');
                            const run = rects.shapedRuns[probe.paragraphText];
                            run.directions ??= {};
                            run.directions[probe.sourceStart] = direction;

                            rects.paintDirections[id] = direction;
                            glyphProofs.push({ scene: scene.name, viewport: [width, height, dpr], id, ...result, direction, pngSha256: sha(Buffer.from(png, 'base64')) });
                        }
                        delete rects.glyphProbes;
                    }

                    if (measured.has(scene.name) && JSON.stringify(measured.get(scene.name)) !== JSON.stringify(rects)) throw new Error(`${kind} geometry differs across profiles: ${scene.name}`);
                    measured.set(scene.name, rects);
                }
            }
        }
        data.chrome = version.product;
        if (inlineDecorationPath) data.glyphProofs = glyphProofs;
        for (const scene of data.cases) scene.rects = measured.get(scene.name);
        await writeFile(path, JSON.stringify(data, null, 2) + '\n');
        console.log(`Recorded ${data.cases.length} ${kind} scenes across ${data.viewports.length * data.devicePixelRatios.length} profiles`);
        await command('Target.closeTarget', { targetId });
    } else {
        for (const [file, key] of [['bootstrap.css', 'css_sha256'], ['LICENSE', 'license_sha256']]) {
            if (sha(await readFile(join(directory, 'bootstrap', file))) !== settings.bootstrap[key]) throw new Error(`The pinned Bootstrap ${file} digest differs from its reviewed source.`);
        }
        const version = await command('Browser.getVersion');
        const cases = previous ? previous.cases : [];
        if (previous && previous.browser.product !== version.product) throw new Error('A new Chrome version requires complete regeneration.');
        for (const fixture of selectedFixtures) {
            let html = await readFile(join(directory, `${fixture}.html`), 'utf8');
            if (html.includes('/* BOOTSTRAP_CSS */')) html = html.replace('/* BOOTSTRAP_CSS */', await readFile(join(directory, 'bootstrap/bootstrap.css'), 'utf8'));
            const pagePath = join(temporary, `${fixture}.html`);
            await writeFile(pagePath, html);
            for (const profile of settings.profiles) {
                const { targetId } = await command('Target.createTarget', { url: 'about:blank' });
                const { sessionId } = await command('Target.attachToTarget', { targetId, flatten: true });
                await command('Page.enable', {}, sessionId);
                await command('DOM.enable', {}, sessionId);
                await command('CSS.enable', {}, sessionId);
                await command('Emulation.setDeviceMetricsOverride', { width: profile.width, height: profile.height, deviceScaleFactor: profile.dpr, mobile: false }, sessionId);
                await command('Emulation.setEmulatedMedia', { media: 'screen', features: [{ name: 'prefers-color-scheme', value: 'light' }, { name: 'prefers-reduced-motion', value: 'reduce' }] }, sessionId);
                await command('Page.navigate', { url: pathToFileURL(pagePath).href }, sessionId);
                let ready = false;
                for (let retry = 0; retry < 100; ++retry) {
                    const response = await command('Runtime.evaluate', { expression: `location.href === ${JSON.stringify(pathToFileURL(pagePath).href)} && document.readyState === "complete"`, returnByValue: true }, sessionId);
                    if (response.result.value) { ready = true; break; }
                    await new Promise(resolve => setTimeout(resolve, 20));
                }
                if (!ready) throw new Error(`Page did not load: ${fixture}`);
                const response = await command('Runtime.evaluate', { expression: `document.fonts.ready.then(() => (${capture.toString()})())`, awaitPromise: true, returnByValue: true }, sessionId);
                if (response.exceptionDetails) throw new Error(JSON.stringify(response.exceptionDetails));
                const reference = response.result.value;
                if (reference.viewport[0] !== profile.width || reference.viewport[1] !== profile.height || reference.clientWidth !== profile.width || reference.devicePixelRatio !== profile.dpr) throw new Error(`Viewport witness mismatch: ${JSON.stringify(reference.viewport)} / ${profile.id}`);
                const { root } = await command('DOM.getDocument', {}, sessionId);
                for (const id of Object.keys(reference.elements)) {
                    const { nodeId } = await command('DOM.querySelector', { nodeId: root.nodeId, selector: `#${id}` }, sessionId);
                    reference.elements[id].platformFonts = (await command('CSS.getPlatformFontsForNode', { nodeId }, sessionId)).fonts;
                }
                const screenshot = await command('Page.captureScreenshot', { format: 'png', captureBeyondViewport: false, fromSurface: true }, sessionId);
                const screenshotBytes = Buffer.from(screenshot.data, 'base64');
                const samples = await command('Runtime.evaluate', { expression: `(async () => { const image = await createImageBitmap(await (await fetch('data:image/png;base64,${screenshot.data}')).blob()); const canvas = new OffscreenCanvas(image.width, image.height); const context = canvas.getContext('2d'); context.drawImage(image, 0, 0); return ${JSON.stringify(reference.probes)}.map(probe => ({...probe, rgba: [...context.getImageData(Math.floor(probe.point[0] * devicePixelRatio), Math.floor(probe.point[1] * devicePixelRatio), 1, 1).data]})); })()`, awaitPromise: true, returnByValue: true }, sessionId);
                if (samples.exceptionDetails) throw new Error(JSON.stringify(samples.exceptionDetails));
                reference.probes = samples.result.value;
                reference.browser = version;
                reference.profile = profile;
                reference.sourceSha256 = sha(html);
                reference.screenshotSha256 = sha(screenshotBytes);
                reference.screenshotSize = [screenshotBytes.readUInt32BE(16), screenshotBytes.readUInt32BE(20)];
                if (reference.screenshotSize[0] !== profile.width*profile.dpr || reference.screenshotSize[1] !== profile.height*profile.dpr) throw new Error('Screenshot device-pixel size differs from the profile.');
                const name = `${fixture}-${profile.id}`;
                await mkdir(join(directory, 'chrome'), { recursive: true });
                await writeFile(join(directory, 'chrome', `${name}.png`), screenshotBytes);
                await writeFile(join(directory, 'chrome', `${name}.json`), JSON.stringify(reference, null, 2) + '\n');
                const entry = { id: name, fixture, profile: profile.id, reference: `chrome/${name}.json`, screenshot: `chrome/${name}.png` };
                const existing = cases.findIndex(item => item.id === name);
                if (existing < 0) cases.push(entry); else cases[existing] = entry;
                console.log(`Recorded ${name}, ${Object.keys(reference.metrics).length} font profiles`);
                await command('Target.closeTarget', { targetId });
            }
        }
        const defaults = new Map();
        for (const entry of cases.filter(entry => entry.fixture === 'ua-defaults')) {
            const reference = JSON.parse(await readFile(join(directory, entry.reference), 'utf8'));
            const style = reference.elements.html.style;
            defaults.set(entry.profile, { sourceReference: entry.reference, family: style['font-family'], size: Number.parseFloat(style['font-size']), weight: Number.parseInt(style['font-weight']), direction: style.direction, style: style['font-style'], normalLineHeight: reference.elements.sample.bounds[3] });
        }
        for (const entry of cases) {
            if (!defaults.has(entry.profile)) throw new Error('The captured UA default font profile is missing.');
            const reference = JSON.parse(await readFile(join(directory, entry.reference), 'utf8'));
            reference.deviceDefaultFont = defaults.get(entry.profile);
            const defaultFont = reference.deviceDefaultFont;
            const defaultReference = JSON.parse(await readFile(join(directory, defaultFont.sourceReference), 'utf8'));
            const defaultKey = JSON.stringify([defaultFont.family.replace(/["']/g, '').toLowerCase(), defaultFont.size, defaultFont.weight, defaultFont.direction, defaultFont.style, 0, 0]);
            if (!defaultReference.metrics[defaultKey] || !defaultReference.normalMetrics[defaultKey]) throw new Error('The actual default-font measurements are missing.');
            for (const [key, values] of Object.entries(defaultReference.metrics)) {
                if (!defaultReference.normalMetrics[key]) throw new Error('A recorded font profile lacks its normal measurement.');
                if (!Object.hasOwn(reference.metrics, key)) {
                    reference.metrics[key] = values;
                    reference.normalMetrics[key] = defaultReference.normalMetrics[key];
                    reference.metricSources = { ...(reference.metricSources || {}), [key]: defaultFont.sourceReference };
                }
            }
            await writeFile(join(directory, entry.reference), JSON.stringify(reference, null, 2) + '\n');
        }
        await writeFile(join(directory, 'manifest.json'), JSON.stringify({ browser: version, choices: settings.choices, bootstrap: settings.bootstrap, cases }, null, 2) + '\n');
    }
} finally {
    try { await command('Browser.close'); } catch {}
    child.kill();
    await exited;
    await rm(temporary, { recursive: true, force: true, maxRetries: 5, retryDelay: 100 });
}

