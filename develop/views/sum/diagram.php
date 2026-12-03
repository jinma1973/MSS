<?php
/**
 * Диаграмма баллов: рисунок экрана суммы (записка, §6; в v2 — lib/classSummaryTableSVG.php).
 *
 * Разметка перенесена из v2 целиком: градиенты, маски, полосы и подписи. На каждого музыканта —
 * своя полоса со своим цветом, а поверх неё градиент от красного к зелёному; маски показывают его
 * только в кольце кружка и в цифрах, поэтому полосы не залезают друг на друга. Цвет полосы,
 * место кружка и ширина картинки считаются в PointsColor и PointsDiagram и приходят сюда готовыми
 * числами: шаблон ничего не считает.
 *
 * Размер шрифта задан разметкой внутри картинки, а не в main.css: на текст внутри SVG действует
 * общее правило таблицы стилей (* {font-size: 12pt}), и объявление из CSS перебило бы размер
 * рисунка. В v2 здесь стоял тот же style (classSummaryTableSVG.php).
 *
 * @var array{width: string, height: string, stripHeight: string, font: string, opacity: string,
 *            radiusX: string, radiusY: string, pointerWidth: string, pointerStroke: string,
 *            rows: list<array{Название: string, Баллы: string, Цвет: string, Верх: string,
 *                             Середина: string, Точка: string, Подпись: string, X: string}>} $svg
 */
?>
<svg width="<?= e($svg['width']) ?>" height="<?= e($svg['height']) ?>">
<defs>
<linearGradient id="GradientRedGreenSoft" x1="0" x2="1" y1="0" y2="0">
<stop offset="0%" stop-color="#fdc3c3"/>
<stop offset="50%" stop-color="#e0e0e0"/>
<stop offset="100%" stop-color="#ccf4cc"/>
</linearGradient>
<linearGradient id="GradientRedGreenSaturated" x1="0" x2="1" y1="0" y2="0">
<stop offset="0%" stop-color="#B00000"/>
<stop offset="50%" stop-color="#606060"/>
<stop offset="100%" stop-color="#008000"/>
</linearGradient>
</defs>
<?php foreach ($svg['rows'] as $index => $row): ?>
<?php // Маски нумеруются по строкам: у каждой полосы своя, и номера не должны совпасть с чужими ?>
<mask id="MaskBackground<?= e((string) $index) ?>">
<rect x="0" y="<?= e($row['Верх']) ?>" width="<?= e($svg['width']) ?>" height="<?= e($svg['stripHeight']) ?>" fill="white"/>
</mask>
<mask id="MaskPoints<?= e((string) $index) ?>">
<rect x="0" y="<?= e($row['Верх']) ?>" width="<?= e($svg['width']) ?>" height="<?= e($svg['stripHeight']) ?>" fill="black"/>
<ellipse cx="<?= e($row['X']) ?>" cy="<?= e($row['Середина']) ?>" rx="<?= e($svg['radiusX']) ?>" ry="<?= e($svg['radiusY']) ?>" fill="black" stroke="white" stroke-width="<?= e($svg['pointerStroke']) ?>"/>
<text x="<?= e($row['X']) ?>" y="<?= e($row['Точка']) ?>" dx="-.1em" dy="-.2em" style="font-size: <?= e($svg['font']) ?>; font-weight: bold" fill="white" text-anchor="middle" textLength="<?= e($svg['pointerWidth']) ?>" lengthAdjust="spacingAndGlyphs"><?= e($row['Баллы']) ?></text>
</mask>
<rect x="0" y="<?= e($row['Верх']) ?>" width="<?= e($svg['width']) ?>" height="<?= e($svg['stripHeight']) ?>" fill="#<?= e($row['Цвет']) ?>" mask="url(#MaskBackground<?= e((string) $index) ?>)"/>
<rect x="0" y="<?= e($row['Верх']) ?>" width="<?= e($svg['width']) ?>" height="<?= e($svg['stripHeight']) ?>" fill="url(#GradientRedGreenSaturated)" mask="url(#MaskPoints<?= e((string) $index) ?>)"/>
<text x="0" y="<?= e($row['Подпись']) ?>" dy="-.3em" style="font-size: <?= e($svg['font']) ?>" textLength="<?= e($svg['width']) ?>" lengthAdjust="spacingAndGlyphs" opacity="<?= e($svg['opacity']) ?>"><?= e($row['Название']) ?></text>
<?php endforeach; ?>
</svg>
