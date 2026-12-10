#property strict
#property version "1.00"
#property description "Duplikat read-only loaded-history reporter. Dedicated chart, demo accounts only; MT4 history completeness is unverified."

#include "../common/DuplikatFinancial.mqh"

input string ServiceUrl="https://your-duplikat.example";
input string AgentToken="";
input bool AllowLocalHttp=false;
input bool AllowLiveTrading=false;
int history_login=0;
long history_mode=ACCOUNT_TRADE_MODE_DEMO;
string history_server="";

bool FinancialIdentityValid()
{
   return history_login>0 && AccountNumber()==history_login && AccountServer()==history_server && IsConnected() &&
      AccountInfoInteger(ACCOUNT_TRADE_MODE)==history_mode && (history_mode==ACCOUNT_TRADE_MODE_DEMO || (AllowLiveTrading && history_mode==ACCOUNT_TRADE_MODE_REAL));
}

string FinancialAccountJson()
{
   return "{\"platform\":\"mt4\",\"login\":"+FinancialJson(IntegerToString(history_login))+",\"server\":"+FinancialJson(history_server)+
      ",\"demo\":"+(history_mode==ACCOUNT_TRADE_MODE_DEMO ? "true" : "false")+",\"live_opt_in\":"+(AllowLiveTrading ? "true" : "false")+",\"currency\":"+FinancialJson(AccountCurrency())+"}";
}

bool FinancialClosedOrder(string &json)
{
   string symbol=OrderSymbol();
   int type=OrderType();
   if((type!=OP_BUY && type!=OP_SELL) || OrderCloseTime()<=0 || OrderTicket()<1) return false;
   bool symbolAvailable=FinancialReference(symbol,40);
   string p="",c="",s="",v="",q="";
   if(!FinancialMoney(OrderProfit(),p) || !FinancialMoney(OrderCommission(),c) || !FinancialMoney(OrderSwap(),s) ||
      !FinancialMoney(OrderLots(),v) || OrderLots()<0) return false;
   bool priceAvailable=OrderClosePrice()>=0 && FinancialMoney(OrderClosePrice(),q,10);
   string ticket=IntegerToString(OrderTicket());
   json="{\"external_id\":"+FinancialJson(ticket)+",\"broker_time_ms\":"+IntegerToString((long)OrderCloseTime()*1000)+
      ",\"kind\":\"close\",\"basis\":\"closed_trade\",\"position_ref\":"+FinancialJson(ticket)+",\"order_ref\":"+FinancialJson(ticket)+
      ",\"symbol\":"+(symbolAvailable ? FinancialJson(symbol) : "null")+",\"side\":"+FinancialJson(type==OP_BUY ? "buy" : "sell")+
      ",\"volume\":"+FinancialJson(v)+",\"volume_unit\":\"lots\",\"price\":"+(priceAvailable ? FinancialJson(q) : "null")+",\"currency\":"+FinancialJson(AccountCurrency())+
      ",\"gross_profit\":"+FinancialJson(p)+",\"commission\":"+FinancialJson(c)+",\"swap\":"+FinancialJson(s)+
      ",\"fee\":\"0\",\"cashflow\":\"0\",\"costs_complete\":true,\"source_revision\":null}";
   return true;
}

void FinancialCollect(const long from,const long to,const int index,int &total,int &next,bool &complete,string &reason,string &deals,string &historyDigest)
{
   complete=false; reason="loaded_history_only";
   if(!FinancialIdentityValid()) { reason="history_unavailable"; return; }
   total=OrdersHistoryTotal();
   if(total<0 || total>100000000) { total=0; reason="history_unavailable"; return; }
   if(index>total) { next=0; reason="history_changed"; return; }
   next=MathMin(total,index+200);
   for(int offset=index;offset<next;offset++)
   {
      if(!OrderSelect(offset,SELECT_BY_POS,MODE_HISTORY)) { deals=""; reason="history_unavailable"; next=index; return; }
      int type=OrderType();
      if(type>=OP_BUYLIMIT && type<=OP_SELLSTOP) continue;
      if(type!=OP_BUY && type!=OP_SELL) { reason="unsupported_deal"; continue; }
      long time=(long)OrderCloseTime()*1000;
      if(time<from || time>to) continue;
      string deal="";
      if(!FinancialClosedOrder(deal)) { reason="precision_unavailable"; continue; }
      if(deals!="") deals+=",";
      deals+=deal;
   }
   if(OrdersHistoryTotal()!=total || !FinancialIdentityValid()) { deals=""; reason="history_changed"; next=index; }
}

int OnInit()
{
   history_login=AccountNumber(); history_server=AccountServer(); history_mode=AccountInfoInteger(ACCOUNT_TRADE_MODE);
   if(!FinancialIdentityValid() || !FinancialInitialize(ServiceUrl,AgentToken,AllowLocalHttp)) return INIT_FAILED;
   return EventSetTimer(5) ? INIT_SUCCEEDED : INIT_FAILED;
}
void OnDeinit(const int reason) { EventKillTimer(); }
void OnTimer() { FinancialPoll(); }
