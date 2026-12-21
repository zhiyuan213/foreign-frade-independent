export function canPurchase(p){return Boolean(p && p.id > 0 && p.available && p.price !== '' && p.price != null);}
export function normalizeQuantity(value,max=99){const n=Number(value);return Math.max(1,Math.min(Math.max(1,max),Number.isFinite(n)?Math.floor(n):1));}
