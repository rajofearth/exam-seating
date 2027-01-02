<?php
declare(strict_types=1);

// Suggestions never change an assignment. Rank exact evidence ahead of spelling similarity.
function reviewSuggestions(array $paper, array $courses): array {
    $code = strtoupper(trim($paper['courseCode']));
    $name = planSubjectKey($paper['courseName']);
    $class = planClassKey($paper['className']);
    $ranked = [];
    foreach ($courses as $key=>$c) {
        $subject = planSubjectKey($c['name']);
        $score = ($code === $c['code'] ? 8 : 0) + ($name && $name === $subject ? 7 : 0);
        if (!$score && strlen($name)>5 && abs(strlen($name)-strlen($subject)) <= 2
            && strlen($subject)<150 && levenshtein($name,$subject)<=2) $score = 4;
        if (!$score) continue;
        if ($class === planClassKey($c['className'])) $score += 3;
        if (count($paper['students']) === $c['count']) $score += 2;
        $ranked[$key] = $score;
    }
    arsort($ranked);
    $options = [];
    foreach (array_slice($ranked,0,5,true) as $key=>$score) $options[] = $courses[$key];
    return $options;
}

function renderFileReview(array $papers, ?array $coverage, array $failed): string {
    $rows = [];
    foreach ($failed as $file=>$reason) {
        $rows[] = box('review-item','<strong>'.h($file).'</strong><p>'.h($reason).'</p>'
            .actionButton('dismiss_failed','btn-ghost btn-sm','Dismiss','x',['id'=>$file]));
    }
    foreach ($papers as $p) {
        $course = $coverage['courses'][$coverage['paperKeys'][$p['id']] ?? ''] ?? null;
        $reason = $course['error'] ?? '';
        if (!$p['courseCode'] || $p['courseCode']==='DSC-1/COURSE/101') $reason = 'Missing or unclear course code.';
        elseif (!$p['courseName']) $reason = 'Missing or unclear course name.';
        elseif (!$p['date'] || !planStartTime($p['time'])) $reason = 'Missing or unclear exam date or time.';
        elseif ($coverage && !$course) $reason = 'Class and code do not match this sheet. Check the selected sitting.';
        if (!$reason) continue;
        $options = '';
        foreach (reviewSuggestions($p,$coverage['courses'] ?? []) as $suggestion) {
            $label = $suggestion['className'].' · '.$suggestion['code'].' · '.$suggestion['name'].' · '.$suggestion['count'].' seats';
            $options .= '<option data-class="'.h($suggestion['className']).'" data-code="'.h($suggestion['code']).'" data-name="'.h($suggestion['name']).'">'.h($label).'</option>';
        }
        $choices = $options ? '<label>Possible matches in this plan<select class="review-choice"><option value="">Choose a match or edit below</option>'.$options.'</select></label>' : '';
        $inputs = '';
        foreach (['className'=>'Class','courseCode'=>'Course code','date'=>'Exam date','time'=>'Time (10.00 AM to 11.00 AM)','courseName'=>'Course name'] as $key=>$label)
            $inputs .= '<label>'.$label.'<input name="'.$key.'" value="'.h($p[$key]).'" required></label>';
        $rows[] = '<form class="review-item" data-paper="'.h($p['id']).'"><strong>'.h($p['fileName']).'</strong>'
            .span('paper-sub',count($p['students']).' students').'<p>'.h($reason).'</p>'.$choices
            .box('review-fields',$inputs).'<button type="submit" class="btn btn-primary btn-sm">Save correction</button></form>';
    }
    if (!$rows) return '';
    $count = count($rows);
    $label = $count === 1 ? 'Review 1 file' : "Review $count files";
    $head = box('modal-head','<div><h2 id="review-title">'.$label.'</h2><p>Corrections apply to this workspace only.</p></div>'
        .'<button type="button" aria-label="Close review" class="icon-btn-lg" data-action="close_review">'.iconSvg('x',16).'</button>');
    return actionButton('review_files','btn-surface btn-block review-open',$label,'pdf')
        .'<dialog id="file-review" aria-labelledby="review-title">'.$head
        .'<input type="search" id="review-search" placeholder="Find a file, class or course" aria-label="Filter files">'
        .box('review-list',implode('',$rows)).'<p id="review-empty" hidden>No matching files.</p></dialog>';
}
