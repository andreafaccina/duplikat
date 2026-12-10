#property strict
#property version "1.10"
#property description "Duplikat MT4 demo bridge. HTTPS polling, durable command journal, no automatic order retry."

#include "../common/DuplikatBridge.mqh"
#include "../common/DuplikatRisk.mqh"

input string ServiceUrl="https://your-duplikat.example";
input string AgentToken="";
input bool AllowLocalHttp=false;
input bool AllowLiveTrading=false;
input bool UseLocalRelay=false;
input string LocalRelayUrl="http://127.0.0.1:8091";
input string DuplikatSymbols="EURUSD,GBPUSD";
input int MaximumSlippagePoints=20;

int mt4_expected_login=0;
long mt4_expected_mode=ACCOUNT_TRADE_MODE_DEMO;
string mt4_expected_server="";
string mt4_known_ticket[];
string mt4_known_reference[];
long mt4_known_volume[];
bool mt4_continuity=true;
string mt4_book_path="";
bool mt4_book_valid=true;
string mt4_saved_book_signature="";

bool TerminalIdentityValid()
{
   return IsConnected() && AccountInfoInteger(ACCOUNT_TRADE_MODE)==mt4_expected_mode &&
          (mt4_expected_mode==ACCOUNT_TRADE_MODE_DEMO || (AllowLiveTrading && mt4_expected_mode==ACCOUNT_TRADE_MODE_REAL)) &&
          AccountNumber()==mt4_expected_login && AccountServer()==mt4_expected_server;
}

int OnInit()
{
   mt4_expected_mode=AccountInfoInteger(ACCOUNT_TRADE_MODE);
   if((mt4_expected_mode!=ACCOUNT_TRADE_MODE_DEMO && !(AllowLiveTrading && mt4_expected_mode==ACCOUNT_TRADE_MODE_REAL)) || AccountNumber()<1)
   {
      Print("Duplikat MT4: a demo account is required. Real and contest accounts are rejected.");
      return INIT_FAILED;
   }
   if(MaximumSlippagePoints<0 || MaximumSlippagePoints>100)
   {
      Print("Duplikat MT4: MaximumSlippagePoints must be between 0 and 100.");
      return INIT_PARAMETERS_INCORRECT;
   }
   if(!BridgeConfigureSymbols(DuplikatSymbols))
   {
      Print("Duplikat MT4: DuplikatSymbols must list 1 to 10 distinct available broker symbols (ASCII letters, digits, _, ., # or -; maximum 40 characters each).");
      return INIT_PARAMETERS_INCORRECT;
   }
   mt4_expected_login=AccountNumber();
   mt4_expected_server=AccountServer();
   string scope="mt4-"+IntegerToString(mt4_expected_login)+"-"+mt4_expected_server+(mt4_expected_mode==ACCOUNT_TRADE_MODE_REAL ? "-live" : "");
   if(!BridgeInitialize(ServiceUrl,AgentToken,AllowLocalHttp,scope)) return INIT_FAILED;
   if(!BridgeEventsInitialize(scope)) { BridgeShutdown(); Print("Duplikat: event journal cannot be opened safely."); return INIT_FAILED; }
   mt4_book_path=bridge_journal_directory+"mt4-lineage.csv";
   Mt4LoadBook();
   if(UseLocalRelay && !BridgeEnableLocalRelay(LocalRelayUrl,true)) return INIT_FAILED;
   if(UseLocalRelay ? !EventSetMillisecondTimer(50) : !EventSetTimer(2)) return INIT_FAILED;
   return INIT_SUCCEEDED;
}

void OnDeinit(const int reason)
{
   EventKillTimer();
   BridgeShutdown();
}

void OnTimer()
{
   Mt4CaptureHistoryEvents();
   BridgePoll();
}

int Mt4KnownIndex(const string ticket)
{
   for(int index=0;index<ArraySize(mt4_known_ticket);index++) if(mt4_known_ticket[index]==ticket) return index;
   return -1;
}

void Mt4Remember(const string ticket,const string reference,const long volume)
{
   int index=Mt4KnownIndex(ticket);
   if(index<0)
   {
      index=ArraySize(mt4_known_ticket);
      ArrayResize(mt4_known_ticket,index+1);
      ArrayResize(mt4_known_reference,index+1);
      ArrayResize(mt4_known_volume,index+1);
   }
   mt4_known_ticket[index]=ticket;
   mt4_known_reference[index]=reference;
   mt4_known_volume[index]=volume;
}

void Mt4LoadBook()
{
   int handle=FileOpen(mt4_book_path,FILE_READ|FILE_CSV|FILE_ANSI|FILE_COMMON,'|');
   if(handle==INVALID_HANDLE)
   {
      mt4_book_valid=!FileIsExist(mt4_book_path,FILE_COMMON) && !FileIsExist(mt4_book_path+".ready",FILE_COMMON);
      return;
   }
   while(!FileIsEnding(handle))
   {
      string ticket=FileReadString(handle);
      string reference=FileReadString(handle);
      string volume=FileReadString(handle);
      if(BridgeDigits(ticket) && BridgeDigits(reference) && BridgeDigits(volume)) Mt4Remember(ticket,reference,StringToInteger(volume));
      else if(ticket!="" || reference!="" || volume!="") mt4_book_valid=false;
   }
   FileClose(handle);
}

bool Mt4SaveBook()
{
   if(!mt4_book_valid) return false;
   string signature="book:";
   for(int index=0;index<ArraySize(mt4_known_ticket);index++) signature+=mt4_known_ticket[index]+":"+mt4_known_reference[index]+":"+IntegerToString(mt4_known_volume[index])+";";
   if(signature==mt4_saved_book_signature) return true;
   string temporary=mt4_book_path+".next";
   int handle=FileOpen(temporary,FILE_WRITE|FILE_CSV|FILE_ANSI|FILE_COMMON,'|');
   if(handle==INVALID_HANDLE) return false;
   bool saved=true;
   for(int index=0;index<ArraySize(mt4_known_ticket);index++)
      if(FileWrite(handle,mt4_known_ticket[index],mt4_known_reference[index],IntegerToString(mt4_known_volume[index]))==0) saved=false;
   FileFlush(handle);
   FileClose(handle);
   if(!saved || !FileMove(temporary,FILE_COMMON,mt4_book_path,FILE_COMMON|FILE_REWRITE)) return false;
   handle=FileOpen(mt4_book_path+".ready",FILE_WRITE|FILE_TXT|FILE_ANSI|FILE_COMMON);
   if(handle==INVALID_HANDLE) return false;
   saved=FileWriteString(handle,"1\r\n")>0;
   FileFlush(handle); FileClose(handle);
   if(saved) mt4_saved_book_signature=signature;
   return saved;
}

string Mt4FromTicket(string comment)
{
   StringToLower(comment);
   int marker=StringFind(comment,"from #");
   int offset=6;
   if(marker<0) { marker=StringFind(comment,"from#"); offset=5; }
   if(marker<0) return "";
   string ticket="";
   for(int index=marker+offset;index<StringLen(comment);index++)
   {
      ushort character=StringGetCharacter(comment,index);
      if(character<48 || character>57) break;
      ticket+=ShortToString(character);
   }
   return BridgeDigits(ticket) ? ticket : "";
}

long Mt4Micros(const double lots)
{
   return (long)MathRound(lots*1000000.0);
}

bool Mt4ServerOffset(int &offset)
{
   long difference=(long)TimeCurrent()-(long)TimeGMT();
   if(TimeCurrent()<=0 || MathAbs((double)difference)>50400) { offset=0; return false; }
   offset=(int)(MathRound((double)difference/900.0)*900.0);
   return MathAbs((double)(difference-offset))<=15;
}

string Mt4Fingerprint()
{
   string fingerprint="";
   int count=OrdersTotal();
   for(int index=0;index<count;index++)
   {
      if(!OrderSelect(index,SELECT_BY_POS,MODE_TRADES)) return "";
      if(OrderType()!=OP_BUY && OrderType()!=OP_SELL) continue;
      fingerprint+=IntegerToString(OrderTicket())+":"+IntegerToString(Mt4Micros(OrderLots()))+":"+
                   DoubleToString(OrderStopLoss(),8)+":"+DoubleToString(OrderTakeProfit(),8)+";";
   }
   return "snapshot:"+fingerprint;
}

bool Mt4AddSymbol(const string symbol,string &names[],string &json)
{
   for(int index=0;index<ArraySize(names);index++) if(names[index]==symbol) return true;
   if(!SymbolSelect(symbol,true)) return false;
   long minimum=Mt4Micros(MarketInfo(symbol,MODE_MINLOT));
   long maximum=Mt4Micros(MarketInfo(symbol,MODE_MAXLOT));
   long step=Mt4Micros(MarketInfo(symbol,MODE_LOTSTEP));
   double contract=MarketInfo(symbol,MODE_LOTSIZE);
   int digits=(int)MarketInfo(symbol,MODE_DIGITS);
   if(minimum<1 || step<1 || maximum<minimum || contract<=0 || digits<0 || digits>10) return false;
   int size=ArraySize(names);
   ArrayResize(names,size+1); names[size]=symbol;
   if(json!="") json+=",";
   json+="{\"name\":"+BridgeJsonString(symbol)+",\"min_lot_micros\":"+IntegerToString(minimum)+",\"max_lot_micros\":"+
         IntegerToString(maximum)+",\"lot_step_micros\":"+IntegerToString(step)+",\"contract_size\":"+
         BridgeJsonString(DoubleToString(contract,8))+",\"digits\":"+IntegerToString(digits)+
         ",\"base_currency\":"+BridgeAssetJson(SymbolInfoString(symbol,SYMBOL_CURRENCY_BASE))+
         ",\"quote_currency\":"+BridgeAssetJson(SymbolInfoString(symbol,SYMBOL_CURRENCY_PROFIT))+
         ",\"isin\":null,\"expiration_at\":"+BridgeExpirationJson((long)MarketInfo(symbol,MODE_EXPIRATION))+
         ",\"economics\":"+DuplikatRiskSymbol(symbol)+"}";
   return true;
}

string TerminalSnapshotBody(const string sessionId,const long sequence,const long observedAt)
{
   if(!TerminalIdentityValid()) return "";
   string fingerprint=Mt4Fingerprint();
   if(fingerprint=="") return "";
   int offset=0;
   bool continuous=Mt4ServerOffset(offset) && mt4_book_valid;
   string names[];
   string symbols="";
   for(int index=0;index<ArraySize(bridge_configured_symbols);index++)
      if(!Mt4AddSymbol(bridge_configured_symbols[index],names,symbols)) return "";
   string positions="";
   string eventPositions="";
   string presentTickets[];
   string presentReferences[];
   long presentVolumes[];
   bool unmappedTickets[];
   string presentSymbols[];
   int presentSides[];
   int presentMagics[];
   int completedIndices[];
   int markets=0;
   for(int index=0;index<OrdersTotal();index++)
   {
      if(!OrderSelect(index,SELECT_BY_POS,MODE_TRADES)) return "";
      if(OrderType()!=OP_BUY && OrderType()!=OP_SELL) continue;
      if(++markets>200) return "";
      string ticket=IntegerToString(OrderTicket());
      string symbol=OrderSymbol();
      long volume=Mt4Micros(OrderLots());
      string comment=OrderComment();
      int known=Mt4KnownIndex(ticket);
      string reference=known>=0 ? mt4_known_reference[known] : ticket;
      string ancestor=Mt4FromTicket(comment);
      int ancestorIndex=Mt4KnownIndex(ancestor);
      if(known<0 && ancestor!="")
      {
         if(ancestorIndex<0) continuous=false;
         else reference=mt4_known_reference[ancestorIndex];
      }
      int current=ArraySize(presentTickets);
      ArrayResize(presentTickets,current+1); ArrayResize(presentReferences,current+1); ArrayResize(presentVolumes,current+1);
      ArrayResize(unmappedTickets,current+1); ArrayResize(presentSymbols,current+1); ArrayResize(presentSides,current+1); ArrayResize(presentMagics,current+1);
      presentTickets[current]=ticket; presentReferences[current]=reference; presentVolumes[current]=volume;
      unmappedTickets[current]=known<0 && ancestor=="";
      presentSymbols[current]=symbol; presentSides[current]=OrderType(); presentMagics[current]=OrderMagicNumber();
      long opened=((long)OrderOpenTime()-offset)*1000;
      if(opened<1) opened=1;
      if(positions!="") positions+=",";
      eventPositions+=reference+"|"+ticket+"|"+symbol+"|"+(OrderType()==OP_BUY ? "buy" : "sell")+"|"+IntegerToString(volume)+"|"+
         DoubleToString(OrderStopLoss(),8)+"|"+DoubleToString(OrderTakeProfit(),8)+"\n";
      positions+="{\"position_ref\":"+BridgeJsonString(reference)+",\"ticket\":"+BridgeJsonString(ticket)+",\"symbol\":"+BridgeJsonString(symbol)+
                 ",\"side\":"+BridgeJsonString(OrderType()==OP_BUY ? "buy" : "sell")+",\"volume_micros\":"+IntegerToString(volume)+
                 ",\"opened_at\":"+IntegerToString(opened)+",\"stop_loss\":"+BridgeJsonString(DoubleToString(OrderStopLoss(),8))+
                 ",\"take_profit\":"+BridgeJsonString(DoubleToString(OrderTakeProfit(),8))+",\"magic\":"+IntegerToString(OrderMagicNumber())+
                 ",\"comment\":"+BridgeJsonString(comment)+"}";
      if(!Mt4AddSymbol(symbol,names,symbols)) return "";
   }
   for(int index=0;index<ArraySize(mt4_known_ticket);index++)
   {
      bool present=false;
      bool mappedSuccessor=false;
      for(int current=0;current<ArraySize(presentTickets);current++)
      {
         if(presentTickets[current]==mt4_known_ticket[index]) present=true;
         if(presentReferences[current]==mt4_known_reference[index]) mappedSuccessor=true;
      }
      if(present || mappedSuccessor || mt4_known_volume[index]==0) continue;
      if(!OrderSelect((int)StringToInteger(mt4_known_ticket[index]),SELECT_BY_TICKET) || OrderCloseTime()==0)
      {
         continuous=false;
         continue;
      }
      bool ambiguousSuccessor=false;
      for(int current=0;current<ArraySize(presentTickets);current++)
      {
         if(unmappedTickets[current] && presentSymbols[current]==OrderSymbol() && presentSides[current]==OrderType() && presentMagics[current]==OrderMagicNumber())
            ambiguousSuccessor=true;
      }
      // Some MT4 brokers replace tickets after a partial close. Only an explicit lineage comment can establish the successor.
      if(Mt4Micros(OrderLots())<mt4_known_volume[index] || ambiguousSuccessor) continuous=false;
      else
      {
         int completed=ArraySize(completedIndices);
         ArrayResize(completedIndices,completed+1); completedIndices[completed]=index;
      }
   }
   if(Mt4Fingerprint()!=fingerprint || !TerminalIdentityValid()) return "";
   if(continuous)
   {
      for(int index=0;index<ArraySize(completedIndices);index++) mt4_known_volume[completedIndices[index]]=0;
      for(int index=0;index<ArraySize(presentTickets);index++) Mt4Remember(presentTickets[index],presentReferences[index],presentVolumes[index]);
      if(!Mt4SaveBook()) { mt4_book_valid=false; continuous=false; }
   }
   mt4_continuity=continuous;
   BridgeEventsObserve(eventPositions);
   string account="{\"platform\":\"mt4\",\"login\":"+BridgeJsonString(IntegerToString(AccountNumber()))+",\"server\":"+BridgeJsonString(AccountServer())+
                  ",\"demo\":"+(mt4_expected_mode==ACCOUNT_TRADE_MODE_DEMO ? "true" : "false")+",\"live_opt_in\":"+(AllowLiveTrading ? "true" : "false")+",\"hedged\":true,\"connected\":true,\"trade_allowed\":"+
                  (IsTradeAllowed() && AccountInfoInteger(ACCOUNT_TRADE_ALLOWED) && AccountInfoInteger(ACCOUNT_TRADE_EXPERT) ? "true" : "false")+
                  ",\"currency\":"+BridgeJsonString(AccountCurrency())+",\"economics\":"+DuplikatRiskAccount()+"}";
   return "{\"session_id\":"+BridgeJsonString(sessionId)+",\"sequence\":"+IntegerToString(sequence)+",\"observed_at\":"+IntegerToString(observedAt)+
          ",\"account\":"+account+",\"symbols\":["+symbols+"],\"positions\":["+positions+"],\"receipts\":"+BridgeReceiptJson()+
          ",\"event_journal\":"+BridgeEventsJson()+",\"continuity_ok\":"+(continuous ? "true" : "false")+"}";
}

int mt4_event_history_index=0;
long mt4_event_history_anchor=0,mt4_event_history_pass=0;
ulong mt4_event_history_last=0;

void Mt4CaptureHistoryOrder(const int index,const long anchor)
{
   if(!OrderSelect(index,SELECT_BY_POS,MODE_HISTORY)) { BridgeEventsGap(); return; }
   if((OrderType()!=OP_BUY && OrderType()!=OP_SELL) || OrderCloseTime()<=0 || (long)OrderCloseTime()<anchor) return;
   string ticket=IntegerToString(OrderTicket());
   int known=Mt4KnownIndex(ticket);
   string reference=known>=0 ? mt4_known_reference[known] : ticket;
   BridgeEventsRecord("deal",reference,ticket,OrderSymbol(),OrderType()==OP_BUY ? "buy" : "sell",Mt4Micros(OrderLots()),
      DoubleToString(OrderStopLoss(),8),DoubleToString(OrderTakeProfit(),8),"mt4-deal:"+ticket+":"+IntegerToString((long)OrderCloseTime()));
}

void Mt4CaptureHistoryEvents()
{
   ulong micros=GetMicrosecondCount();
   if(!TerminalIdentityValid() || (mt4_event_history_last>0 && micros-mt4_event_history_last<1000000)) return;
   mt4_event_history_last=micros;
   if(mt4_event_history_anchor==0)
   {
      mt4_event_history_anchor=bridge_events_broker_cursor>0 ? bridge_events_broker_cursor/1000-5 : (long)TimeCurrent()-5;
      mt4_event_history_pass=(long)TimeCurrent();
      BridgeEventsGap(); // MT4 only exposes locally loaded history, not a complete broker event feed.
   }
   int total=OrdersHistoryTotal();
   if(total<0) { BridgeEventsGap(); return; }
   for(int index=total-1;index>=0 && index>=total-128;index--) Mt4CaptureHistoryOrder(index,mt4_event_history_anchor);
   int end=MathMin(total,mt4_event_history_index+32);
   for(int index=mt4_event_history_index;index<end;index++) Mt4CaptureHistoryOrder(index,mt4_event_history_anchor);
   mt4_event_history_index=end;
   if(mt4_event_history_index>=total)
   {
      BridgeEventsCheckpoint(mt4_event_history_pass*1000);
      mt4_event_history_anchor=mt4_event_history_pass-5;
      mt4_event_history_pass=(long)TimeCurrent();
      mt4_event_history_index=0;
   }
}

void Mt4Reject(BridgeReceipt &receipt,const string code)
{
   receipt.status="rejected"; receipt.error_code=code; receipt.volume_micros=-1; receipt.ticket="";
}

void Mt4TradeFailure(BridgeReceipt &receipt,const int code)
{
   receipt.status=(code==128 || code==6 || code==2 || code==1 || code==0) ? "unknown" : "rejected";
   receipt.error_code="MT4_"+IntegerToString(code);
   receipt.volume_micros=-1;
}

bool Mt4VolumeValid(const string symbol,const long micros,const bool fullClose)
{
   long minimum=Mt4Micros(MarketInfo(symbol,MODE_MINLOT));
   long maximum=Mt4Micros(MarketInfo(symbol,MODE_MAXLOT));
   long step=Mt4Micros(MarketInfo(symbol,MODE_LOTSTEP));
   return micros>0 && maximum>0 && step>0 && micros<=maximum && (fullClose || (micros>=minimum && micros%step==0));
}

void TerminalExecute(const BridgeCommand &command,BridgeReceipt &receipt)
{
   if(command.netting)
   {
      receipt.command_id=command.id; receipt.status="rejected"; receipt.ticket="";
      receipt.volume_micros=-1; receipt.error_code="MT4_NETTING_UNSUPPORTED";
      return;
   }
   receipt.command_id=command.id; receipt.status="unknown"; receipt.ticket=""; receipt.volume_micros=-1; receipt.error_code="EXECUTION_NOT_CONFIRMED";
   if(!TerminalIdentityValid() || !mt4_continuity || command.expires_at<=BridgeNowMillis()) { Mt4Reject(receipt,"DEMO_IDENTITY_OR_CONTINUITY_REQUIRED"); return; }
   if(!IsTradeAllowed() || !AccountInfoInteger(ACCOUNT_TRADE_ALLOWED) || !AccountInfoInteger(ACCOUNT_TRADE_EXPERT) || IsTradeContextBusy()) { Mt4Reject(receipt,"TRADING_NOT_ALLOWED"); return; }
   if(!BridgeSupportedSymbol(command.symbol)) { Mt4Reject(receipt,"SYMBOL_NOT_SUPPORTED"); return; }
   if(command.kind=="open" && !BridgeConfiguredSymbol(command.symbol)) { Mt4Reject(receipt,"SYMBOL_NOT_CONFIGURED"); return; }
   if(!SymbolSelect(command.symbol,true)) { Mt4Reject(receipt,"SYMBOL_NOT_AVAILABLE"); return; }
   int digits=(int)MarketInfo(command.symbol,MODE_DIGITS);
   datetime lastQuote=(datetime)MarketInfo(command.symbol,MODE_TIME);
   if(lastQuote<=0 || TimeCurrent()-lastQuote>10) { Mt4Reject(receipt,"QUOTE_STALE"); return; }
   double price=MarketInfo(command.symbol,command.side=="buy" ? MODE_ASK : MODE_BID);
   if(price<=0 || digits<0 || digits>10) { Mt4Reject(receipt,"QUOTE_INVALID"); return; }
   if(command.kind=="open")
   {
      if(!Mt4VolumeValid(command.symbol,command.volume_micros,false)) { Mt4Reject(receipt,"VOLUME_INVALID"); return; }
      int matching=0;
      for(int index=0;index<OrdersTotal();index++)
      {
         if(!OrderSelect(index,SELECT_BY_POS,MODE_TRADES)) { receipt.error_code="POSITIONS_UNAVAILABLE"; return; }
         if(OrderMagicNumber()==command.magic && (OrderType()==OP_BUY || OrderType()==OP_SELL)) matching++;
      }
      if(matching>0) { receipt.error_code="MAGIC_ALREADY_PRESENT"; return; }
      if(AccountFreeMarginCheck(command.symbol,command.side=="buy" ? OP_BUY : OP_SELL,(double)command.volume_micros/1000000.0)<=0) { Mt4Reject(receipt,"INSUFFICIENT_MARGIN"); return; }
      if(!TerminalIdentityValid() || command.expires_at<=BridgeNowMillis()) { Mt4Reject(receipt,"COMMAND_EXPIRED"); return; }
      ResetLastError();
      int ticket=OrderSend(command.symbol,command.side=="buy" ? OP_BUY : OP_SELL,(double)command.volume_micros/1000000.0,
                           NormalizeDouble(price,digits),MaximumSlippagePoints,NormalizeDouble(command.stop_loss,digits),NormalizeDouble(command.take_profit,digits),
                           "DK:"+StringSubstr(command.id,0,24),command.magic,0,clrNONE);
      if(ticket<1) { Mt4TradeFailure(receipt,GetLastError()); return; }
      receipt.ticket=IntegerToString(ticket);
      if(!TerminalIdentityValid()) { receipt.error_code="IDENTITY_CHANGED_DURING_EXECUTION"; return; }
      if(!OrderSelect(ticket,SELECT_BY_TICKET) || OrderCloseTime()!=0) { receipt.error_code="OPEN_REQUIRES_RECONCILIATION"; return; }
      receipt.volume_micros=Mt4Micros(OrderLots()); receipt.status="filled"; receipt.error_code="";
      return;
   }
   long requestedTicket=StringToInteger(command.ticket);
   if(requestedTicket<1 || requestedTicket>2147483647 || !OrderSelect((int)requestedTicket,SELECT_BY_TICKET) || OrderCloseTime()!=0) { Mt4Reject(receipt,"TARGET_POSITION_NOT_OPEN"); return; }
   if(OrderSymbol()!=command.symbol || OrderMagicNumber()!=command.magic || (OrderType()!=OP_BUY && OrderType()!=OP_SELL) ||
      (OrderType()==OP_BUY ? "buy" : "sell")!=command.side) { Mt4Reject(receipt,"TARGET_POSITION_MISMATCH"); return; }
   receipt.ticket=command.ticket;
   long before=Mt4Micros(OrderLots());
   if(command.kind=="close")
   {
      if(command.volume_micros>before || !Mt4VolumeValid(command.symbol,command.volume_micros,command.volume_micros==before)) { Mt4Reject(receipt,"CLOSE_VOLUME_INVALID"); return; }
      long remainder=before-command.volume_micros;
      if(remainder>0 && !Mt4VolumeValid(command.symbol,remainder,false)) { Mt4Reject(receipt,"CLOSE_REMAINDER_INVALID"); return; }
      double closePrice=MarketInfo(command.symbol,command.side=="buy" ? MODE_BID : MODE_ASK);
      if(!TerminalIdentityValid() || command.expires_at<=BridgeNowMillis()) { Mt4Reject(receipt,"COMMAND_EXPIRED"); return; }
      ResetLastError();
      if(!OrderClose((int)requestedTicket,(double)command.volume_micros/1000000.0,NormalizeDouble(closePrice,digits),MaximumSlippagePoints,clrNONE)) { Mt4TradeFailure(receipt,GetLastError()); return; }
      if(!TerminalIdentityValid()) { receipt.error_code="IDENTITY_CHANGED_DURING_EXECUTION"; return; }
      receipt.status="filled"; receipt.volume_micros=command.volume_micros; receipt.error_code="";
      return;
   }
   if(command.kind=="amend")
   {
      double stop=NormalizeDouble(command.stop_loss,digits),target=NormalizeDouble(command.take_profit,digits);
      if(MathAbs(OrderStopLoss()-stop)<MarketInfo(command.symbol,MODE_POINT)/2 && MathAbs(OrderTakeProfit()-target)<MarketInfo(command.symbol,MODE_POINT)/2)
      { receipt.status="filled"; receipt.volume_micros=0; receipt.error_code=""; return; }
      double openPrice=OrderOpenPrice();
      if(!TerminalIdentityValid() || command.expires_at<=BridgeNowMillis()) { Mt4Reject(receipt,"COMMAND_EXPIRED"); return; }
      ResetLastError();
      if(!OrderModify((int)requestedTicket,openPrice,stop,target,0,clrNONE)) { Mt4TradeFailure(receipt,GetLastError()); return; }
      if(!TerminalIdentityValid()) { receipt.error_code="IDENTITY_CHANGED_DURING_EXECUTION"; return; }
      receipt.status="filled"; receipt.volume_micros=0; receipt.error_code="";
      return;
   }
   Mt4Reject(receipt,"COMMAND_NOT_SUPPORTED");
}
