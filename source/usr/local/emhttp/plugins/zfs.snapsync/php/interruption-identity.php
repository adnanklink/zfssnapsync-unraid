<?php
/** The token digest ties the exact interrupted stream to its verified receiver.
 * Names alone cannot establish continuity across a pool or host replacement. */
function zfsas_interruption_digest(array $rows): string
{
    $keys=[];
    foreach ($rows as $row) {
        $identity=[];
        foreach (['source','sourceDatasetGuid','receiverEndpoint','destination','destinationDatasetGuid','resumeHash'] as $field) {
            if (!is_string($row[$field] ?? null) || $row[$field]==='') throw new InvalidArgumentException('Incomplete interruption evidence.');
            $identity[]=$row[$field];
        }
        $keys[]=json_encode($identity,JSON_THROW_ON_ERROR);
    }
    sort($keys,SORT_STRING);
    return hash('sha256',json_encode($keys,JSON_THROW_ON_ERROR));
}
