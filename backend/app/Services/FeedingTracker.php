<?php
namespace App\Services;

/**
 * Pure state transition. A confirmed weight requires consecutive stable samples.
 * A session survives brief tag absence, but never a telemetry gap or motor epoch.
 */
class FeedingTracker
{
    public function advance(array $s, array $sample, int $grace, float $minimum): array
    {
        ['at'=>$at,'session'=>$session,'sequence'=>$sequence,'epoch'=>$epoch,'weight'=>$weight,
            'identity'=>$identity,'pet'=>$pet,'idle'=>$idle] = $sample;
        $weightReference=$sample['weight_reference']??null;
        if (($s['session']??null)===$session && $sequence<=($s['sequence']??0)) {
            return [$s,null,null];
        }
        if (($s['session']??null)!==$session || ($s['epoch']??null)!==$epoch || !$idle
            || ($s['weight_reference']??null)!==$weightReference
            || $at-($s['at']??0)>8) {
            $s=[];
        }
        $s['session']=$session; $s['epoch']=$epoch;
        $s['sequence']=$sequence; $s['at']=$at;
        if ($weightReference!==null) $s['weight_reference']=$weightReference;
        if (!$idle) return [$s,null,null];

        $identified = null;
        if ($identity==='known') {
            if (($s['last_pet']??null)!==$pet || $at-($s['last_seen']??0)>$grace) $identified=$pet;
            $s['last_pet']=$pet; $s['last_seen']=$at;
        }

        $previous=$s['candidate']??null;
        $isClose=$weight!==null && $previous!==null && abs($previous-$weight)<=$minimum/2;
        $s['candidate']=$weight;
        $s['steady']=$weight===null?0:($isClose?min(3,($s['steady']??0)+1):1);
        $confirmed=$s['steady']>=3;
        $baseline=$s['baseline']??null;
        $visit=$s['visit']??null;
        $entry=null;

        if ($visit && $at-$visit['last_tag'] >= $grace) {
            // A final weight observed within the attribution window stays with that visit.
            $entry=$this->finish($visit,$minimum);
            $baseline=$visit['end'];
            $visit=null;
        }
        if ($visit && $identity!=='none') {
            if ($identity==='ambiguous' || ($visit['pet']!==null && $visit['pet']!==$pet) ||
                ($identity==='known' && $visit['status']==='unidentified')) {
                $visit['status']='ambiguous'; $visit['pet']=null;
            }
            $visit['last_tag']=$at;
        }

        if ($confirmed) {
            if ($visit && $weight-$visit['end'] >= $minimum) {
                // A refill or plate rebound makes the interval ambiguous; discard the unfinished drop.
                $visit=null;
                $baseline=$weight;
            }
            if (!$visit && $identity!=='none' && ($weightReference===null || $identity==='known')) {
                $visit=$this->start($at,$identity,$pet,$weight);
            } elseif (!$visit && $weightReference===null && $baseline!==null && $baseline-$weight >= $minimum) {
                $entry ??= $this->finish([
                    'start_at'=>$at,'end_at'=>$at,'start'=>$baseline,'end'=>$weight,
                    'pet'=>null,'status'=>'unidentified'
                ],$minimum);
            }
            if ($visit && $weight <= $visit['end']-$minimum) {
                $visit['end']=$weight;
                $visit['end_at']=$at;
            }
            if ($baseline===null || abs($weight-$baseline)>=$minimum || $visit) $baseline=$weight;
        }
        $s['visit']=$visit; $s['baseline']=$baseline;
        return [$s,$entry,$identified];
    }

    private function start(int $at,string $identity,?int $pet,float $weight): array
    {
        return ['start_at'=>$at,'end_at'=>$at,'last_tag'=>$at,'start'=>$weight,'end'=>$weight,
            'pet'=>$identity==='known'?$pet:null,
            'status'=>match($identity){'known'=>'identified','ambiguous'=>'ambiguous',default=>'unidentified'}];
    }

    private function finish(array $visit,float $minimum): ?array
    {
        $drop=$visit['start']-$visit['end'];
        if ($drop<$minimum) return null;
        return ['pet_id'=>$visit['pet'],'identification'=>$visit['status'],
            'started_at'=>gmdate('Y-m-d H:i:s',$visit['start_at']),
            'ended_at'=>gmdate('Y-m-d H:i:s',$visit['end_at']),
            'duration_seconds'=>$visit['end_at']-$visit['start_at'],
            'initial_grams'=>round($visit['start'],2),'final_grams'=>round($visit['end'],2),
            'consumed_grams'=>round($drop,2)];
    }
}
