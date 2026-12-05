// Only ordinary editing forms participate. Credentials and one-time codes must
// never be inspected or persisted by the draft guard. All state stays in memory.
const guardedForms=new Set(['request-form','user-form','group-form','feedback-form']);

/** Compare successful form fields, including repeated names and empty values.
 * Field order and the order of checkbox values are not meaningful changes;
 * duplicate values still retain their count. No trimming or coercion is done.
 */
export function formSnapshot(entries){
 const fields=new Map();
 for(const [name,value] of entries){
  const values=fields.get(name)||[];
  values.push(value);fields.set(name,values);
 }
 return JSON.stringify([...fields].sort(([a],[b])=>a<b?-1:a>b?1:0).map(([name,values])=>[
  name,values.map(value=>JSON.stringify(value)).sort(),
 ]));
}

export class FormGuard{
 #read=null;
 #baseline='';
 track(formId,readEntries){
  this.clear();
  if(!guardedForms.has(formId))return;
  this.#baseline=formSnapshot(readEntries());
  this.#read=readEntries;
 }
 get dirty(){return this.#read!==null&&formSnapshot(this.#read())!==this.#baseline;}
 clear(){this.#read=null;this.#baseline='';}
}
