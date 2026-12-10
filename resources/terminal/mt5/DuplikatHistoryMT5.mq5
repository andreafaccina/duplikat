#property strict
#property version "1.00"
#property description "Duplikat read-only financial history reporter. Install on a dedicated chart. Demo accounts only."

#include "../common/DuplikatFinancial.mqh"

input string ServiceUrl="https://your-duplikat.example";
input string AgentToken="";
input bool AllowLocalHttp=false;
input bool AllowLiveTrading=false;
long history_login=0;
long history_mode=ACCOUNT_TRADE_MODE_DEMO;
string history_server="";

bool FinancialIdentityValid()
{
   return history_login>0 && AccountInfoInteger(ACCOUNT_LOGIN)==history_login && AccountInfoString(ACCOUNT_SERVER)==history_server &&
      AccountInfoInteger(ACCOUNT_TRADE_MODE)==history_mode && (history_mode==ACCOUNT_TRADE_MODE_DEMO || (AllowLiveTrading && history_mode==ACCOUNT_TRADE_MODE_REAL)) && (bool)TerminalInfoInteger(TERMINAL_CONNECTED);
}

string FinancialAccountJson()
{
   return "{\"platform\":\"mt5\",\"login\":"+FinancialJson(IntegerToString(history_login))+",\"server\":"+FinancialJson(history_server)+
      ",\"demo\":"+(history_mode==ACCOUNT_TRADE_MODE_DEMO ? "true" : "false")+",\"live_opt_in\":"+(AllowLiveTrading ? "true" : "false")+",\"currency\":"+FinancialJson(AccountInfoString(ACCOUNT_CURRENCY))+"}";
}

bool FinancialDeal(const ulong ticket,string &json,bool &supported,string &failure)
{
   failure="history_unavailable";
   long type=0,entry=0,position=0,order=0,time=0;
   double profit=0,commission=0,swap=0,fee=0,volume=0,price=0;
   string symbol="";
   if(!HistoryDealGetInteger(ticket,DEAL_TYPE,type) || !HistoryDealGetInteger(ticket,DEAL_ENTRY,entry) ||
      !HistoryDealGetInteger(ticket,DEAL_POSITION_ID,position) || !HistoryDealGetInteger(ticket,DEAL_ORDER,order) ||
      !HistoryDealGetInteger(ticket,DEAL_TIME_MSC,time) || !HistoryDealGetDouble(ticket,DEAL_PROFIT,profit) ||
      !HistoryDealGetDouble(ticket,DEAL_COMMISSION,commission) || !HistoryDealGetDouble(ticket,DEAL_SWAP,swap) ||
      !HistoryDealGetDouble(ticket,DEAL_FEE,fee) || !HistoryDealGetDouble(ticket,DEAL_VOLUME,volume) || time<1 || position<0 || order<0) return false;
   bool priceRead=HistoryDealGetDouble(ticket,DEAL_PRICE,price);
   bool symbolAvailable=HistoryDealGetString(ticket,DEAL_SYMBOL,symbol) && FinancialReference(symbol,40);
   bool market=type==DEAL_TYPE_BUY || type==DEAL_TYPE_SELL;
   bool cash=type==DEAL_TYPE_BALANCE || type==DEAL_TYPE_CREDIT || type==DEAL_TYPE_BONUS;
   bool cancelled=type==DEAL_TYPE_BUY_CANCELED || type==DEAL_TYPE_SELL_CANCELED;
   bool adjustment=type==DEAL_TYPE_CHARGE || type==DEAL_TYPE_CORRECTION || type==DEAL_TYPE_COMMISSION ||
      type==DEAL_TYPE_COMMISSION_DAILY || type==DEAL_TYPE_COMMISSION_MONTHLY || type==DEAL_TYPE_COMMISSION_AGENT_DAILY ||
      type==DEAL_TYPE_COMMISSION_AGENT_MONTHLY || type==DEAL_TYPE_INTEREST || type==DEAL_DIVIDEND || type==DEAL_DIVIDEND_FRANKED || type==DEAL_TAX;
   failure="unsupported_deal";
   if(!market && !cash && !adjustment && !cancelled) return false;
   if(cash && (commission!=0 || swap!=0 || fee!=0)) return false;
   string kind=market ? (entry==DEAL_ENTRY_IN ? "open" : "close") : (cash ? "cashflow" : "adjustment");
   bool precise=!cancelled && (!market || entry==DEAL_ENTRY_IN || entry==DEAL_ENTRY_OUT || entry==DEAL_ENTRY_OUT_BY);
   if(!precise) { kind="adjustment"; supported=false; }
   string p="",c="",s="",f="",v="",q="";
   failure="precision_unavailable";
   if(!FinancialMoney(profit,p) || !FinancialMoney(commission,c) || !FinancialMoney(swap,s) || !FinancialMoney(fee,f) ||
      !FinancialMoney(volume,v) || volume<0) return false;
   bool priceAvailable=priceRead && price>=0 && FinancialMoney(price,q,10);
   string reference=position>0 ? FinancialJson(IntegerToString(position)) : "null";
   string orderRef=order>0 ? FinancialJson(IntegerToString(order)) : "null";
   json="{\"external_id\":"+FinancialJson(StringFormat("%I64u",ticket))+",\"broker_time_ms\":"+IntegerToString(time)+
      ",\"kind\":"+FinancialJson(kind)+",\"basis\":\"deal_cashflow\",\"position_ref\":"+reference+",\"order_ref\":"+orderRef+
      ",\"symbol\":"+(symbolAvailable ? FinancialJson(symbol) : "null")+",\"side\":"+(market ? FinancialJson(type==DEAL_TYPE_BUY ? "buy" : "sell") : "null")+
      ",\"volume\":"+(market ? FinancialJson(v) : "null")+",\"volume_unit\":"+(market ? "\"lots\"" : "null")+
      ",\"price\":"+(market && priceAvailable ? FinancialJson(q) : "null")+",\"currency\":"+FinancialJson(AccountInfoString(ACCOUNT_CURRENCY))+
      ",\"gross_profit\":"+FinancialJson(cash ? "0" : p)+",\"commission\":"+FinancialJson(c)+",\"swap\":"+FinancialJson(s)+
      ",\"fee\":"+FinancialJson(f)+",\"cashflow\":"+FinancialJson(cash ? p : "0")+",\"costs_complete\":"+(precise ? "true" : "false")+",\"source_revision\":null}";
   return true;
}

string FinancialHistoryDigest(const int total)
{
   string fingerprint="DuplikatFinancialHistory/v1|"+IntegerToString(total)+"|";
   for(int index=0;index<total;index++)
   {
      ulong ticket=HistoryDealGetTicket(index);
      string deal="";
      string failure="";
      bool supported=true;
      if(ticket==0) return "";
      if(!FinancialDeal(ticket,deal,supported,failure)) deal="unavailable:"+failure;
      StringAdd(fingerprint,StringFormat("%I64u",ticket)+":"+deal+"\n");
      if(StringLen(fingerprint)>10000000) return "";
   }
   uchar bytes[],key[],digest[];
   int length=StringToCharArray(fingerprint,bytes,0,WHOLE_ARRAY,CP_UTF8);
   if(length<1 || ArrayResize(bytes,length-1)!=length-1 || CryptEncode(CRYPT_HASH_SHA256,bytes,key,digest)!=32) return "";
   string hex="";
   for(int index=0;index<32;index++) hex+=StringFormat("%02x",digest[index]);
   return hex;
}

void FinancialCollect(const long from,const long to,const int index,int &total,int &next,bool &complete,string &reason,string &deals,string &historyDigest)
{
   if(!FinancialIdentityValid() || !HistorySelect((datetime)(from/1000),(datetime)(to/1000))) return;
   total=HistoryDealsTotal();
   if(total>10000) { reason="window_too_large"; return; }
   if(index>total) { next=0; reason="history_changed"; return; }
   historyDigest=FinancialHistoryDigest(total);
   if(historyDigest=="") { reason="history_unavailable"; return; }
   complete=true; reason="ok";
   next=MathMin(total,index+200);
   for(int offset=index;offset<next;offset++)
   {
      ulong ticket=HistoryDealGetTicket(offset);
      long time=0;
      if(ticket==0 || !HistoryDealGetInteger(ticket,DEAL_TIME_MSC,time)) { deals=""; complete=false; reason="history_unavailable"; next=index; return; }
      if(time<from || time>to) continue;
      string deal="";
      string failure="";
      bool supported=true;
      if(!FinancialDeal(ticket,deal,supported,failure))
      {
         complete=false; reason=failure;
         if(failure=="history_unavailable") { deals=""; next=index; return; }
         continue;
      }
      if(!supported) { complete=false; reason="unsupported_deal"; }
      if(deals!="") deals+=",";
      deals+=deal;
   }
   if(HistoryDealsTotal()!=total || FinancialHistoryDigest(total)!=historyDigest || !FinancialIdentityValid()) { deals=""; complete=false; reason="history_changed"; next=index; }
}

int OnInit()
{
   history_login=AccountInfoInteger(ACCOUNT_LOGIN); history_server=AccountInfoString(ACCOUNT_SERVER); history_mode=AccountInfoInteger(ACCOUNT_TRADE_MODE);
   if(!FinancialIdentityValid() || !FinancialInitialize(ServiceUrl,AgentToken,AllowLocalHttp)) return INIT_FAILED;
   return EventSetTimer(5) ? INIT_SUCCEEDED : INIT_FAILED;
}
void OnDeinit(const int reason) { EventKillTimer(); }
void OnTimer() { FinancialPoll(); }
