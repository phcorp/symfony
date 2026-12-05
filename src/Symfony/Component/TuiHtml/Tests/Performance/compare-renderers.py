#!/usr/bin/env python3
#
# This file is part of the Symfony package.
#
# (c) Fabien Potencier <fabien@symfony.com>
#
# For the full copyright and license information, please view the LICENSE
# file that was distributed with this source code.
#
"""Compare source-frozen renderers in independent, alternating PHP processes."""
import argparse, os, hashlib, json, pathlib, shutil, statistics, subprocess, sys, tempfile
BASE = pathlib.Path(__file__).resolve().parent

EXCLUDED = {'Tests', 'vendor', '.git', '__pycache__', '.phpstan', 'phpstan-cache', '.php-cs-fixer.cache', '.DS_Store'}

def excluded(parts):
    return any(part in EXCLUDED or part.startswith('.phpunit') for part in parts)

def manifest(root):
    values = {}
    for package in ('src/Symfony/Bridge/TuiHtml', 'src/Symfony/Component/HtmlRenderer', 'src/Symfony/Component/TuiHtml', 'src/Symfony/Component/Tui'):
        folder = root / package
        if folder.exists():
            for file in sorted(folder.rglob('*')):
                relative = file.relative_to(folder)
                if excluded(relative.parts):
                    continue
                if file.is_symlink() and file.is_dir():
                    raise RuntimeError('Production directory symlink needs explicit source audit: '+str(file))
                if file.is_file():
                    if not file.resolve().is_relative_to(root.resolve()):
                        raise RuntimeError('Source symlink escaped selected tree: '+str(file))
                    values[str(file.relative_to(root))] = hashlib.sha256(file.read_bytes()).hexdigest()
    return values

def freeze(root, target):
    before = manifest(root)
    for package in ('src/Symfony/Bridge/TuiHtml', 'src/Symfony/Component/HtmlRenderer', 'src/Symfony/Component/TuiHtml', 'src/Symfony/Component/Tui'):
        source = root / package
        if source.exists():
            shutil.copytree(source, target / package, ignore=lambda folder, names: [name for name in names if excluded((name,))], symlinks=False)
    after = manifest(root)
    copied = manifest(target)
    if before != after or before != copied:
        raise RuntimeError('Source changed or copy differs during coherent freeze: '+str(root))
    return copied

def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--repository', type=pathlib.Path, default=next((parent for parent in BASE.parents if (parent / 'src/Symfony/Component/TuiHtml').is_dir()), None))
    parser.add_argument('--baseline', default='0a58181346c337a9d4299080f233f35d2fcc41af')
    parser.add_argument('--autoload', type=pathlib.Path)
    parser.add_argument('--execute', action='store_true', help='Run the frozen comparison; otherwise only prepare sources.')
    parser.add_argument('--php', default='php')
    parser.add_argument('--samples', type=int, choices=(1, 9), default=9)
    parser.add_argument('--output', required=True, type=pathlib.Path)
    args = parser.parse_args()
    if args.repository is None:
        parser.error('--repository is required outside the Symfony checkout.')
    repository = args.repository.resolve(strict=True)
    autoload = (args.autoload or repository / 'src/Symfony/Component/TuiHtml/vendor/autoload.php').resolve(strict=True)
    baseline = subprocess.run(['git', 'rev-parse', '--verify', args.baseline+'^{commit}'], cwd=repository, check=True, capture_output=True, text=True).stdout.strip()
    run = pathlib.Path(tempfile.mkdtemp(prefix='html-renderer-benchmark-')).resolve()
    harness_names = ('worker.php', 'VisualCells.php', 'compare-renderers.py', 'calibrate.php', 'workload.php')
    harness_before = {name: hashlib.sha256((BASE / name).read_bytes()).hexdigest() for name in harness_names}
    harness_root = run / 'harness'
    harness_root.mkdir()
    for name in harness_names:
        shutil.copyfile(BASE / name, harness_root / name)
    if {name: hashlib.sha256((harness_root / name).read_bytes()).hexdigest() for name in harness_names} != harness_before:
        raise RuntimeError('Harness changed while freezing.')
    export = run / 'baseline-export'
    export.mkdir()
    archive = run / 'baseline.tar'
    packages = [package for package in ('src/Symfony/Component/Tui', 'src/Symfony/Bridge/TuiHtml', 'src/Symfony/Component/TuiHtml', 'src/Symfony/Component/HtmlRenderer') if subprocess.run(['git', 'cat-file', '-e', baseline+':'+package], cwd=repository, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL).returncode == 0]
    if 'src/Symfony/Bridge/TuiHtml' not in packages:
        raise RuntimeError('The baseline must contain the original Bridge/TuiHtml implementation.')
    with archive.open('wb') as stream:
        subprocess.run(['git', 'archive', '--format=tar', baseline, *packages], cwd=repository, check=True, stdout=stream)
    subprocess.run(['tar', '-xf', str(archive), '-C', str(export)], check=True)
    metadata = {'baseline_commit': baseline, 'baseline_archive_sha256': hashlib.sha256(archive.read_bytes()).hexdigest(), 'candidate_repository': str(repository), 'autoload': str(autoload)}
    roots, witnesses = {}, {}
    for generation, source in [('baseline', export), ('native', repository)]:
        roots[generation] = run / generation
        witnesses[generation] = freeze(source, roots[generation])
        (roots[generation] / 'source-manifest.json').write_text(json.dumps(witnesses[generation], sort_keys=True))
    receipts, comparisons = [], []
    result = {'status': 'incomplete', 'metadata': metadata, 'frozen_sources': witnesses, 'receipts': receipts, 'comparisons': comparisons, 'run': str(run), 'harness': harness_before, 'calibrations': {}}
    output = args.output.resolve()
    if not args.execute:
        result['status'] = 'prepared-not-run'
        output.write_text(json.dumps(result, indent=2))
        print(json.dumps({'status': result['status'], 'run': str(run)}))
        return
    try:
        for generation, source_root in roots.items():
            if manifest(source_root) != witnesses[generation]:
                raise RuntimeError('Frozen source differs before runtime: '+generation)
            calibration = subprocess.run([args.php, '-dpcov.enabled=0', '-dopcache.enable_cli=0', str(harness_root / 'calibrate.php'), str(source_root), str(autoload)], capture_output=True, text=True)
            (run / ('calibration-' + generation + '.json')).write_text(calibration.stdout + calibration.stderr)
            if calibration.returncode:
                raise RuntimeError('Visual hash calibration failed: ' + generation)
            result['calibrations'][generation] = json.loads(calibration.stdout)
            for row in result['calibrations'][generation]['classes'].values():
                relative = str(pathlib.Path(row['path']).relative_to(source_root))
                if witnesses[generation].get(relative) != row['sha256']:
                    raise RuntimeError('Calibration loaded source mismatch: '+relative)
        for workload in ('unchanged', 'text', 'class', 'scroll'):
            for count in (24, 200, 1000):
                group = []
                for sample in range(args.samples):
                    pair = {}
                    for generation in (('baseline', 'native') if sample % 2 == 0 else ('native', 'baseline')):
                        payload = run / f'payload-{workload}-{count}-{sample}-{generation}'
                        payload.mkdir()
                        environment = dict(os.environ, BENCH_PAYLOAD_DIR=str(payload))
                        environment.pop('NO_COLOR', None)
                        environment.pop('TERM_PROGRAM', None)
                        environment.pop('KONSOLE_VERSION', None)
                        environment.pop('TUI_UPDATE_COMPAT', None)
                        command = [args.php, '-dpcov.enabled=0', '-dopcache.enable_cli=0', '-dmemory_limit=1G', str(harness_root / 'worker.php'), str(roots[generation]), generation, workload, str(count), str(autoload)]
                        process = subprocess.run(command, capture_output=True, text=True, env=environment)
                        print(f'{workload}/{count}: pair {sample + 1}/{args.samples}, {generation}, exit {process.returncode}', file=sys.stderr, flush=True)
                        receipt = {'command': command, 'returncode': process.returncode, 'stderr': process.stderr, 'stdout': process.stdout, 'sample': sample}
                        receipts.append(receipt)
                        if process.returncode:
                            raise RuntimeError(f'Child failed: {generation}/{workload}/{count}/{sample}: {process.returncode}')
                        if process.stderr:
                            raise RuntimeError('Worker emitted stderr; preserve receipt before classification.')
                        data = json.loads(process.stdout)
                        if data['pcov'] != '0' or data['opcache_cli'] != '0' or data['int_size'] != 8:
                            raise RuntimeError('CLI environment differs from canonical protocol.')
                        for row in data['loaded'].values():
                            relative = str(pathlib.Path(row['file']).relative_to(roots[generation]))
                            if witnesses[generation].get(relative) != row['sha256']:
                                raise RuntimeError('Selected loaded source hash mismatch: '+relative)
                        if data['selected_manifest_sha256'] != hashlib.sha256((roots[generation] / 'source-manifest.json').read_bytes()).hexdigest():
                            raise RuntimeError('Child selected manifest changed.')
                        if data['harness'] != harness_before:
                            raise RuntimeError('Child harness source mismatch.')
                        receipt['data'] = data
                        pair[generation] = data
                    if pair['baseline']['html_sha256'] != pair['native']['html_sha256']:
                        raise RuntimeError('Literal workload HTML differs across generations.')
                    equal = all(pair['baseline']['hashes'][phase][field] == pair['native']['hashes'][phase][field] for phase in pair['baseline']['hashes'] for field in ('text', 'visual'))
                    if not equal:
                        comparisons.append({'workload': workload, 'count': count, 'sample': sample, 'semantic_equal': False})
                        raise RuntimeError('Full-frame mismatch: inspect preserved payloads before timing acceptance.')
                    pair['raw_styled_equal'] = all(pair['baseline']['hashes'][phase]['styled'] == pair['native']['hashes'][phase]['styled'] for phase in pair['baseline']['hashes'])
                    group.append(pair)
                    output.write_text(json.dumps(result, indent=2))
                medians = {}
                for generation in ('baseline', 'native'):
                    per_process = {}
                    for phase_name, nested in (('render', None), ('mutation', 'mutation'), ('end_to_end', 'end_to_end')):
                        for field in ('cpu_ms', 'wall_ms'):
                            per_process[phase_name + '_' + field] = [statistics.median((pair[generation]['frames']['round'+str(round_)] if nested is None else pair[generation]['frames']['round'+str(round_)][nested])[field] for round_ in range(4, 12)) for pair in group]
                    medians[generation] = {'per_process': per_process, 'median': {field: statistics.median(values) for field, values in per_process.items()}, 'peaks': [pair[generation]['peak_bytes'] for pair in group], 'cold': [pair[generation]['frames']['cold'] for pair in group], 'build': [pair[generation]['build'] for pair in group]}
                ratios = {field: [new / old if old else None for old, new in zip(medians['baseline']['per_process'][field], medians['native']['per_process'][field])] for field in medians['baseline']['per_process']}
                comparisons.append({'workload': workload, 'count': count, 'semantic_equal': True, 'raw_styled_equal': [pair['raw_styled_equal'] for pair in group], 'results': medians, 'paired_native_over_baseline': ratios})
        for generation, source_root in roots.items():
            if manifest(source_root) != witnesses[generation]:
                raise RuntimeError('Frozen source changed during run.')
        if {name: hashlib.sha256((BASE / name).read_bytes()).hexdigest() for name in harness_names} != harness_before or {name: hashlib.sha256((harness_root / name).read_bytes()).hexdigest() for name in harness_names} != harness_before:
            raise RuntimeError('Harness changed during run.')
        result['status'] = 'source-text-and-visual-frame-equal-not-automatic-performance-acceptance'
    except Exception as error:
        result['error'] = repr(error)
        raise
    finally:
        output.write_text(json.dumps(result, indent=2))

if __name__ == '__main__':
    main()
