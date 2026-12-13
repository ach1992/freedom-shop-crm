"""Structural discovery parity with the real PHP input owner, without a DB."""
import json
from pathlib import Path
import subprocess
import unittest

ROOT=Path(__file__).resolve().parents[1]
OID="a"*32
APPROVAL="b"*64


class OperationContractTests(unittest.TestCase):
    def test_action_dependent_forms(self):
        php=r"""
        require 'src/application.php';
        $in=json_decode(stream_get_contents(STDIN),false,512,JSON_THROW_ON_ERROR);
        $results=[];
        foreach ($in as $q) {
            try {growthOperationInput(json_encode($q,JSON_THROW_ON_ERROR));$results[]=true;}
            catch(Throwable $e) {$results[]=$e->getMessage();}
        }
        echo growthJson(['operations'=>growthApiOperationSchemas(),'intents'=>growthApiIntentSchemas(),
            'transitions'=>GROWTH_TRANSITION_ACTIONS,'kinds'=>GROWTH_REGISTRY_KINDS,
            'analytics'=>growthApiCommands()['analytics'],
            'commercial'=>array_intersect_key(growthApiCommands(),array_flip(['commercial_quote','audience_preview'])),
            'post_commands'=>growthApiOpenApi()['paths']['/api.php']['post']['parameters'][0]['schema']['enum'],
            'openapi'=>growthApiOpenApi()['paths']['/api.php']['post']['requestBody']['content']['application/json']['schema']['oneOf'],
            'results'=>$results]);
        """
        def invoke(requests):
            return json.loads(subprocess.run(["php","-r",php],cwd=ROOT,input=json.dumps(requests),
                text=True,capture_output=True,check=True).stdout)
        contract=invoke([])
        cases=[]
        def case(q,valid):
            cases.append((q,valid))
        def forms(q):
            # Inspect only the advertised structural choices, not Native
            # business rules or an alternative runtime validation engine.
            return [s for s in contract["operations"][q["operation"]]["oneOf"]
                    if set(s["required"])<=q.keys()<=s["properties"].keys()
                    and all("enum" not in p or q[k] in p["enum"]
                            for k,p in s["properties"].items() if k in q)
                    and ("record" not in q or isinstance(q["record"],dict))]
        def complete(q):
            case(q,True)
            selected=forms(q)
            self.assertEqual(len(selected),1,q)
            for field in selected[0]["required"]:
                if field=="operation":continue
                case({k:v for k,v in q.items() if k!=field},False)
        for action in ("preview","execute"):
            extra={"approval":APPROVAL} if action=="execute" else {}
            for mode,verbs in contract["transitions"].items():
                target={"saved_key":OID} if mode=="draft" else {"id":1}
                for verb in verbs:
                    q=dict(operation="transition",action=action,mode=mode,transition=verb,
                           operation_id=OID,**target,**extra)
                    complete(q)
                    case(dict(q,**({"id":1} if mode=="draft" else {"saved_key":OID})),False)
                    case(dict(q,transition="unsupported"),False)
                    if action=="preview":case(dict(q,approval=APPROVAL),False)
            for kind in contract["kinds"]:
                for change in ("upsert","release" if kind=="reservation" else "remove"):
                    q=dict(operation="registry",action=action,kind=kind,change=change,
                           operation_id=OID,record_id="record",**extra)
                    if change=="upsert":q["record"]={}
                    complete(q)
                    case(dict(q,limit=1),False)
                    if change=="upsert":case(dict(q,record=[]),False)
                    else:
                        case(dict(q,record={}),False)
                        case(dict(q,change="remove" if change=="release" else "release"),False)
                    if action=="preview":case(dict(q,approval=APPROVAL),False)
            q=dict(operation="allocation",action=action,operation_id=OID,proposal_id="p",campaign_id="c",
                   seed="seed",treatment_basis_points=5000,**extra)
            complete(q)
            case(dict(q,measurement_end=123),True)
            if action=="preview":case(dict(q,approval=APPROVAL),False)
        for kind in contract["kinds"]:
            q=dict(operation="registry",action="list",kind=kind)
            complete(q)
            case(dict(q,record_id="record",after_record_id="other",limit=1),True)
            case(dict(q,operation_id=OID),False)
        result=invoke([q for q,_ in cases])
        self.assertEqual(result["operations"],contract["operations"])
        self.assertEqual(result["openapi"],[*contract["operations"].values(),*[contract["intents"][a] for a in ("prepare","preview","execute","cancel","reconcile","retry")],contract["analytics"]["parameters"]["query"]["json_schema"],*[contract["commercial"][k]["parameters"]["query"]["json_schema"] for k in ("commercial_quote","audience_preview")]])
        self.assertIn("analytics",result["post_commands"])
        self.assertEqual(result["analytics"]["authorization"],"read")
        self.assertEqual(result["analytics"]["alternate_methods"],["POST"])
        self.assertEqual(len(result["results"]),len(cases))
        for (q,valid),actual in zip(cases,result["results"]):
            with self.subTest(q=q):
                self.assertEqual(len(forms(q)),int(valid),q)
                self.assertEqual(actual is True,valid,(q,actual))


if __name__=="__main__":
    unittest.main()
