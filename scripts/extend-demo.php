<?php
use Drupal\Core\Site\Settings;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
$config = \Drupal::config('bc_borgerforslag.settings');
if (Settings::get('bc_borgerforslag_live_enabled', FALSE) || !$config->get('demo_mode') || !\Drupal::state()->get('bc_borgerforslag.demo_used', FALSE)) {
  throw new RuntimeException('Kræver eksisterende demo uden live-integration.');
}
$staff = ['bc_admin'=>'bc_borgerforslag_admin','bc_moderator'=>'bc_borgerforslag_moderator'];
foreach ($staff as $name=>$role) {
  $u = user_load_by_name($name);
  if (!Role::load($role) || ($u && ((int)$u->id() === 1 || !$u->hasRole($role) || $u->hasPermission('administer users')))) {
    throw new RuntimeException('Uventet rolle eller konto: '.$name.'. UID 1 ændres ikke.');
  }
}
foreach ($staff as $name=>$role) {
  if (user_load_by_name($name)) { echo "$name: findes allerede.\n"; continue; }
  $pass = bin2hex(random_bytes(18));
  User::create(['name'=>$name,'mail'=>$name.'@example.invalid','status'=>1,'pass'=>$pass,'roles'=>[$role]])->save();
  echo "$name: $pass\n";
}
$store = \Drupal::service('bc_borgerforslag.store');
$uid = (int)user_load_by_name('bc_moderator')->id();
$fixtures = [
 ['pending','person','Trygge krydsninger ved skolerne','Etablér bedre belysning og tydelige fodgængerfelter ved kommunens skoler.',0],
 ['pending','organisation','Fælles erhvervsnetværk for unge','Opret et samarbejde mellem virksomheder og uddannelsesinstitutioner om praktikpladser.',0],
 ['pending','person','Flere grønne opholdssteder i bymidten','Skab små grønne mødesteder med siddepladser og skygge i bymidten.',0],
 ['pending','person','Fritidsaktiviteter for alle børn','Undersøg fælles fritidstilbud med lave deltagerbetalinger for kommunens børn.',0],
 ['active','organisation','Bedre cykelparkering ved stationen','Etablér overdækkede cykelstativer og bedre adgangsforhold ved stationen.',48],
 ['active','person','Renere strande og rekreative områder','Etablér flere affaldsstationer ved kommunens populære naturområder.',76],
 ['reached','person','En sammenhængende natursti','Forbind eksisterende naturstier, så flere borgere kan opleve kommunens grønne områder.',100],
 ['political','organisation','Energifællesskaber i lokalområderne','Undersøg mulighederne for fælles lokale energiprojekter og rådgivning.',100],
 ['adopted','person','Bedre tilgængelighed på biblioteket','Forbedr adgangsforholdene og skiltningen for besøgende med funktionsnedsættelser.',100],
 ['declined','person','En ny kommunal svømmehal','Undersøg mulighederne for at etablere yderligere svømmefaciliteter i kommunen.',100],
 ['rejected','organisation','Tilskud til en enkelt privat virksomhed','Forslag om kommunalt tilskud til en bestemt fiktiv virksomheds drift.',0],
 ['rejected','person','Forslag uden kommunalt ansvarsområde','Forslag om at ændre en national lov uden for kommunens kompetence.',0],
 ['closed','person','Flere kommunale byhaver','Undersøg mulighederne for fælles byhaver i kommunens boligområder.',26],
];
$db=\Drupal::database();
$added=0;
foreach ($fixtures as $i=>[$status,$type,$title,$body,$percent]) {
  $key='bc_borgerforslag.demo_extension.v1.'.$i;
  if (\Drupal::state()->get($key)) { continue; }
  $tx=$db->startTransaction();
  try {
    $id=$store->create($title,$body,$type==='organisation'?'Fiktiv lokal virksomhed ApS':'Fiktiv demoborger '.($i+10),$type);
    $transition=static function(string $next,string $note='',string $date='') use($store,$id,$uid): void {
      if (!$store->transition($id,$next,$note,$uid,$date)) { throw new RuntimeException('Demo-statusændring fejlede.'); }
    };
    if ($status==='rejected') { $transition('rejected','Fiktiv afvisning: Uden for kommunens regler eller kompetence.'); }
    elseif ($status!=='pending') {
      $transition('active','Fiktiv godkendelse.');
      $threshold=(int)$store->find($id)['threshold'];
      $target=$percent===100?$threshold:min($threshold-1,(int)floor($threshold*$percent/100));
      if ($target>2000) { throw new RuntimeException('Stemmemålet er for højt til demodata.'); }
      for ($j=0;$j<$target;$j++) { if ($store->seedVote($id,'fixture:extension:'.$i.':'.$j)!=='ok') { throw new RuntimeException('Demostemme fejlede.'); } }
      if (in_array($status,['political','adopted','declined'],TRUE)) {
        $date=(new DateTimeImmutable('+21 days'))->format('Y-m-d');
        $transition('political','Fiktiv politisk behandling.',$date);
        if ($status!=='political') { $transition($status,$status==='adopted'?'Fiktiv beslutning: Vedtaget.':'Fiktiv beslutning: Ikke vedtaget.',$date); }
      } elseif ($status==='closed') { $transition('closed','Fiktiv afslutning af afstemningen.'); }
    }
    \Drupal::state()->set($key,$id);
    unset($tx);
    $added++;
  } catch (Throwable $e) { $tx->rollBack(); \Drupal::state()->delete($key); throw $e; }
}
echo "Nye demoforslag: $added. Eksisterende data bevaret.\n";
