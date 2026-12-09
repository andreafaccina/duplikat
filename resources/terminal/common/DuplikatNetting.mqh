#ifndef DUPLIKAT_NETTING_MQH
#define DUPLIKAT_NETTING_MQH

bool Mt5NettingAllowed()
{
   return EnableNettingFollower && TerminalIdentityValid()
      && AccountInfoInteger(ACCOUNT_MARGIN_MODE)==ACCOUNT_MARGIN_MODE_RETAIL_NETTING
      && (bool)TerminalInfoInteger(TERMINAL_CONNECTED) && (bool)TerminalInfoInteger(TERMINAL_TRADE_ALLOWED)
      && (bool)MQLInfoInteger(MQL_TRADE_ALLOWED) && (bool)AccountInfoInteger(ACCOUNT_TRADE_ALLOWED)
      && (bool)AccountInfoInteger(ACCOUNT_TRADE_EXPERT);
}

bool Mt5NettingPending(const string symbol)
{
   int total=OrdersTotal();
   for(int index=0;index<total;index++)
   {
      if(OrderGetTicket(index)==0 || OrderGetString(ORDER_SYMBOL)==symbol)
         return true;
   }
   return OrdersTotal()!=total;
}

string Mt5NettingUnavailable(const long observedAt)
{
   return "{\"version\":1,\"complete\":false,\"from_ms\":"+IntegerToString(observedAt-86400000)+
      ",\"to_ms\":"+IntegerToString(observedAt)+",\"pending_symbols\":[],\"deals\":[]}";
}

string Mt5NettingSnapshot(const long observedAt)
{
   if(!EnableNettingFollower || AccountInfoInteger(ACCOUNT_MARGIN_MODE)!=ACCOUNT_MARGIN_MODE_RETAIL_NETTING)
      return "null";
   long offset=((long)TimeTradeServer()-(long)TimeGMT())*1000;
   datetime from=(datetime)((observedAt-86400000+offset)/1000);
   if(!HistorySelect(from,TimeTradeServer()+1) || HistoryDealsTotal()>2000)
      return Mt5NettingUnavailable(observedAt);
   int total=HistoryDealsTotal();
   string deals="";
   for(int index=0;index<total;index++)
   {
      ulong ticket=HistoryDealGetTicket(index);
      if(ticket==0) return Mt5NettingUnavailable(observedAt);
      long type=HistoryDealGetInteger(ticket,DEAL_TYPE);
      if(type!=DEAL_TYPE_BUY && type!=DEAL_TYPE_SELL) continue;
      string symbol=HistoryDealGetString(ticket,DEAL_SYMBOL);
      long position=HistoryDealGetInteger(ticket,DEAL_POSITION_ID);
      long volume=Mt5VolumeMicros(HistoryDealGetDouble(ticket,DEAL_VOLUME));
      long timeMs=HistoryDealGetInteger(ticket,DEAL_TIME_MSC)-offset;
      long entry=HistoryDealGetInteger(ticket,DEAL_ENTRY);
      long reason=HistoryDealGetInteger(ticket,DEAL_REASON);
      long magic=HistoryDealGetInteger(ticket,DEAL_MAGIC);
      if(!BridgeSupportedSymbol(symbol) || position<=0 || volume<=0 || timeMs<=0 || magic<0)
         return Mt5NettingUnavailable(observedAt);
      string reasonText=reason==DEAL_REASON_CLIENT ? "client" : reason==DEAL_REASON_MOBILE ? "mobile" :
         reason==DEAL_REASON_WEB ? "web" : reason==DEAL_REASON_EXPERT ? "expert" :
         reason==DEAL_REASON_SL ? "sl" : reason==DEAL_REASON_TP ? "tp" : reason==DEAL_REASON_SO ? "so" : "other";
      if(deals!="") deals+=",";
      deals+="{\"id\":"+BridgeJsonString(Mt5Unsigned(ticket))+",\"position_ref\":"+BridgeJsonString(IntegerToString(position))+
         ",\"symbol\":"+BridgeJsonString(symbol)+",\"side\":"+BridgeJsonString(type==DEAL_TYPE_BUY ? "buy" : "sell")+
         ",\"entry\":"+BridgeJsonString(entry==DEAL_ENTRY_IN ? "in" : entry==DEAL_ENTRY_OUT ? "out" : "inout")+
         ",\"volume_micros\":"+IntegerToString(volume)+",\"magic\":"+IntegerToString(magic)+
         ",\"comment\":"+BridgeJsonString(HistoryDealGetString(ticket,DEAL_COMMENT))+
         ",\"reason\":"+BridgeJsonString(reasonText)+",\"time_ms\":"+IntegerToString(timeMs)+"}";
   }
   string pending="", names[];
   int orders=OrdersTotal();
   for(int index=0;index<orders;index++)
   {
      if(OrderGetTicket(index)==0) return Mt5NettingUnavailable(observedAt);
      string name=OrderGetString(ORDER_SYMBOL);
      bool found=false;
      for(int previous=0;previous<ArraySize(names);previous++) if(names[previous]==name) found=true;
      if(found) continue;
      int size=ArraySize(names);
      if(!BridgeSupportedSymbol(name) || size>=500 || ArrayResize(names,size+1)!=size+1)
         return Mt5NettingUnavailable(observedAt);
      names[size]=name;
      if(pending!="") pending+=",";
      pending+=BridgeJsonString(name);
   }
   if(OrdersTotal()!=orders) return Mt5NettingUnavailable(observedAt);
   return "{\"version\":1,\"complete\":true,\"from_ms\":"+IntegerToString((long)from*1000-offset)+
      ",\"to_ms\":"+IntegerToString(observedAt)+",\"pending_symbols\":["+pending+"],\"deals\":["+deals+"]}";
}

string Mt5NettingDigest(const string symbol,const long fromMs)
{
   long offset=((long)TimeTradeServer()-(long)TimeGMT())*1000;
   if(!HistorySelect((datetime)((fromMs+offset)/1000),TimeTradeServer()+1) || HistoryDealsTotal()>2000)
      return "";
   string ids[];
   int total=HistoryDealsTotal();
   for(int index=0;index<total;index++)
   {
      ulong ticket=HistoryDealGetTicket(index);
      if(ticket==0) return "";
      long type=HistoryDealGetInteger(ticket,DEAL_TYPE);
      if((type!=DEAL_TYPE_BUY && type!=DEAL_TYPE_SELL) || HistoryDealGetString(ticket,DEAL_SYMBOL)!=symbol) continue;
      int size=ArraySize(ids);
      if(ArrayResize(ids,size+1)!=size+1) return "";
      ids[size]=Mt5Unsigned(ticket);
   }
   for(int index=1;index<ArraySize(ids);index++)
   {
      string value=ids[index];
      int previous=index-1;
      while(previous>=0 && StringCompare(ids[previous],value)>0)
      {
         ids[previous+1]=ids[previous]; previous--;
      }
      ids[previous+1]=value;
   }
   string joined="NET1,";
   for(int index=0;index<ArraySize(ids);index++) joined+=(index==0 ? "" : ",")+ids[index];
   uchar data[],key[],digest[];
   int size=StringToCharArray(joined,data,0,WHOLE_ARRAY,CP_UTF8);
   if(size<1 || ArrayResize(data,size-1)!=size-1 || CryptEncode(CRYPT_HASH_SHA256,data,key,digest)!=32) return "";
   string result="";
   for(int index=0;index<32;index++) result+=StringFormat("%02x",digest[index]);
   return result;
}

bool Mt5NettingGuard(const BridgeCommand &command,ulong &positionTicket)
{
   if(!Mt5NettingAllowed() || BridgeNowMillis()>=command.expires_at || Mt5NettingPending(command.symbol)
      || Mt5NettingDigest(command.symbol,command.history_from_ms)!=command.history_digest)
      return false;
   if(!PositionSelect(command.symbol)) return command.before_volume_micros==0 && command.position_ref=="0" && command.ticket=="0";
   positionTicket=(ulong)PositionGetInteger(POSITION_TICKET);
   long side=PositionGetInteger(POSITION_TYPE);
   double point=SymbolInfoDouble(command.symbol,SYMBOL_POINT);
   return command.before_volume_micros>0 && Mt5Unsigned(positionTicket)==command.ticket
      && IntegerToString(PositionGetInteger(POSITION_IDENTIFIER))==command.position_ref
      && Mt5VolumeMicros(PositionGetDouble(POSITION_VOLUME))==command.before_volume_micros
      && ((side==POSITION_TYPE_BUY && command.side=="buy") || (side==POSITION_TYPE_SELL && command.side=="sell"))
      && MathAbs(PositionGetDouble(POSITION_SL)-command.stop_loss)<=point*0.1
      && MathAbs(PositionGetDouble(POSITION_TP)-command.take_profit)<=point*0.1;
}

void Mt5ExecuteNetting(const BridgeCommand &command,BridgeReceipt &receipt)
{
   receipt.command_id=command.id; receipt.status="rejected"; receipt.ticket="";
   receipt.volume_micros=-1; receipt.error_code="MT5_NETTING_GUARD";
   ulong positionTicket=0;
   if(!command.netting || (command.kind!="open" && command.kind!="close") || command.issued_at>BridgeNowMillis()+5000
      || command.expires_at-command.issued_at>30000 || !Mt5NettingGuard(command,positionTicket)
      || (command.kind=="open" && !BridgeConfiguredSymbol(command.symbol)) || command.volume_micros<=0
      || !Mt5ValidPrice(command.symbol,command.stop_loss) || !Mt5ValidPrice(command.symbol,command.take_profit))
      return;
   double minimum=SymbolInfoDouble(command.symbol,SYMBOL_VOLUME_MIN), maximum=SymbolInfoDouble(command.symbol,SYMBOL_VOLUME_MAX);
   long minMicros=Mt5VolumeMicros(minimum), maxMicros=Mt5VolumeMicros(maximum);
   long step=Mt5VolumeMicros(SymbolInfoDouble(command.symbol,SYMBOL_VOLUME_STEP));
   long remainder=command.before_volume_micros-command.volume_micros;
   if(minMicros<=0 || step<=0 || command.volume_micros>maxMicros || command.volume_micros%step!=0
      || (command.volume_micros<minMicros && !(command.kind=="close" && remainder==0))
      || (command.kind=="close" && (remainder<0 || (remainder>0 && remainder<minMicros))))
      return;
   MqlTradeRequest request={}; MqlTradeResult result={}; MqlTradeCheckResult check={};
   MqlTick tick={};
   if(!Mt5Quote(command.symbol,tick) || !Mt5FillingMode(command.symbol,request.type_filling)
      || request.type_filling!=ORDER_FILLING_FOK)
   {
      receipt.error_code="MT5_NETTING_REQUIRES_FOK"; return;
   }
   request.action=TRADE_ACTION_DEAL; request.symbol=command.symbol; request.magic=(ulong)command.magic;
   request.comment="DN:"+StringSubstr(command.id,0,24); request.deviation=(ulong)MathMax(0,MathMin(100,DeviationPoints));
   bool buy=command.side=="buy";
   request.type=(command.kind=="open" ? buy : !buy) ? ORDER_TYPE_BUY : ORDER_TYPE_SELL;
   request.volume=(double)command.volume_micros/1000000.0;
   request.price=SymbolInfoInteger(command.symbol,SYMBOL_TRADE_EXEMODE)==SYMBOL_TRADE_EXECUTION_MARKET ? 0 :
      (request.type==ORDER_TYPE_BUY ? tick.ask : tick.bid);
   if(command.kind=="close") request.position=positionTicket;
   else { request.sl=command.stop_loss; request.tp=command.take_profit; }
   if(!OrderCheck(request,check) || !Mt5NettingGuard(command,positionTicket)) return;
   bool sent=OrderSend(request,result);
   receipt.ticket=PositionSelect(command.symbol) ? Mt5Unsigned((ulong)PositionGetInteger(POSITION_TICKET)) : command.ticket;
   receipt.volume_micros=result.volume>0 ? Mt5VolumeMicros(result.volume) : -1;
   if(sent && result.retcode==TRADE_RETCODE_DONE)
   {
      receipt.status="filled"; receipt.error_code="";
      return;
   }
   receipt.status=result.volume>0 || !Mt5KnownRejection(result.retcode) ? "unknown" : "rejected";
   receipt.error_code="MT5_NETTING_SEND_"+IntegerToString(result.retcode);
}

#endif
