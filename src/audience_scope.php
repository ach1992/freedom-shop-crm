<?php
declare(strict_types=1);

/** Structural finite UID upper bound, not a second audience evaluator.
 * The current Native compiler validates live definitions; historic readers
 * deliberately inspect only the identity structure of sealed definitions.
 * Null is an unbounded/unknown scope, not an empty identity set. */
function growthAudienceUidBound(array $definition,bool $sealed=false,?callable $resolve=null,array $active=[]): ?array {
    // A negated finite set does not imply positive inclusion. The bound
    // is structural, never a second tri-state membership evaluator.
    if (($definition['negated']??false)===true) return null;
    if (($definition['kind']??null)==='segment_frozen') {
        $groups=$definition['groups'];
        return growthAudienceUidBound($definition['root'],$sealed,
            static fn(int $id)=>$groups[$id]??null);
    }
    if (($definition['kind']??null)==='segment_ref') {
        if ($resolve===null) return null;
        $bound=[];
        foreach ($definition['segments'] as $id) {
            if (isset($active[$id])) throw new RuntimeException('segment_reference_cycle');
            $node=$resolve($id);
            if ($node===null) return null;
            $child=growthAudienceUidBound($node,$sealed,$resolve,$active+[$id=>true]);
            if ($child===null) return null;
            $bound+=$child;
        }
        return $bound;
    }
    $kind=$definition['kind']??null;
    if (!is_string($kind) || $kind==='') throw new RuntimeException('audience_identity_evidence_invalid');
    if ($kind==='users') {
        $ids=$definition['ids']??null;
        if (!is_array($ids)||!array_is_list($ids)||!$ids)
            throw new RuntimeException('audience_identity_evidence_invalid');
        $bound=[];
        foreach ($ids as $uid) {
            if (!is_int($uid)||$uid<=0||($sealed&&isset($bound[$uid])))
                throw new RuntimeException('audience_identity_evidence_invalid');
            $bound[$uid]=true;
        }
        return $bound;
    }
    if ($kind!=='all' && $kind!=='any') return null;
    $children=$definition['conditions']??null;
    if (!is_array($children)||!array_is_list($children)||!$children)
        throw new RuntimeException('audience_identity_evidence_invalid');
    $bound=null;$unbounded=false;
    foreach ($children as $part) {
        if (!is_array($part)) throw new RuntimeException('audience_identity_evidence_invalid');
        $child=growthAudienceUidBound($part,$sealed,$resolve,$active);
        if ($child===null) {$unbounded=true;continue;}
        $bound=$bound===null?$child:($kind==='all'?array_intersect_key($bound,$child):$bound+$child);
    }
    return $kind==='any'&&$unbounded?null:$bound;
}

function growthAudienceBoundIds(array $bound): array {
    $ids=array_keys($bound);
    sort($ids,SORT_NUMERIC);
    return $ids;
}
