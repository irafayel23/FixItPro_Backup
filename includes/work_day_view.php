<?php
require_once __DIR__.'/classes/BookingWorkDays.php';

function workDayEditor(array $days=[]): void {
    $schedule=array_map(static fn($day)=>[
        'scheduled_at'=>$day['scheduled_at'],'duration_minutes'=>(int)$day['duration_minutes']
    ],$days);
    ?>
    <work-days data-today="<?= date('Y-m-d') ?>" data-days="<?= e(json_encode($schedule)) ?>"></work-days>
    <?php
}

function showWorkDays(array $days,string $heading='Project schedule',bool $cancelled=false): void {
    if (!$days) return;
    $minutes=array_sum(array_column($days,'duration_minutes'));
    ?>
    <section class="card" style="padding:1rem;margin:1rem 0">
      <strong><?= e($heading) ?></strong>
      <p><?= count($days) ?> workdays · <?= round($minutes/60,2) ?> hours · Philippine time</p>
      <?php foreach ($days as $day):
          $start=strtotime($day['scheduled_at']); ?>
        <div style="padding:.5rem 0;border-top:1px solid var(--border);overflow-wrap:anywhere">
          <?= date('D, M j, Y · g:i A',$start) ?> – <?= date('g:i A',$start+60*$day['duration_minutes']) ?>
          <?= $day['completed_at']?' · Completed':($cancelled?' · Cancelled':'') ?>
          <?php if (!empty($day['progress_notes'])): ?><p><?= e($day['progress_notes']) ?></p><?php endif ?>
        </div>
      <?php endforeach ?>
    </section>
    <?php
}
