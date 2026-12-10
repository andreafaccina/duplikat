#property copyright "Duplikat"
#property version   "1.10"
#property strict
#property description "Duplikat HTTPS bridge for demo hedging accounts only."

#include "../common/DuplikatBridge.mqh"
#include "../common/DuplikatRisk.mqh"

input string DuplikatUrl = "https://your-duplikat.example";
input string AgentToken = "";
input bool AllowLocalHttp = false;
input bool AllowLiveTrading = false;
input bool UseLocalRelay = false;
input string LocalRelayUrl = "http://127.0.0.1:8091";
input string DuplikatSymbols = "EURUSD,GBPUSD";
input int DeviationPoints = 20;
input int MaxQuoteAgeSeconds = 20;
input bool EnableNettingFollower = false;

long CapturedLogin = 0;
long CapturedTradeMode=ACCOUNT_TRADE_MODE_DEMO;
string CapturedServer = "";

#include "../common/DuplikatNetting.mqh"

string Mt5Unsigned(const ulong value)
{
   return StringFormat("%I64u", value);
}

long Mt5VolumeMicros(const double lots)
{
   if(!MathIsValidNumber(lots) || lots < 0 || lots > 1000000000.0)
      return -1;
   double scaled = lots * 1000000.0;
   if(MathAbs(scaled - MathRound(scaled)) > 0.0001)
      return -1;
   return (long)MathRound(scaled);
}

bool TerminalIdentityValid()
{
   return CapturedLogin > 0
      && AccountInfoInteger(ACCOUNT_LOGIN) == CapturedLogin
      && AccountInfoString(ACCOUNT_SERVER) == CapturedServer
      && AccountInfoInteger(ACCOUNT_TRADE_MODE) == CapturedTradeMode
      && (CapturedTradeMode==ACCOUNT_TRADE_MODE_DEMO || (AllowLiveTrading && CapturedTradeMode==ACCOUNT_TRADE_MODE_REAL))
      && (AccountInfoInteger(ACCOUNT_MARGIN_MODE) == ACCOUNT_MARGIN_MODE_RETAIL_HEDGING
         || AccountInfoInteger(ACCOUNT_MARGIN_MODE) == ACCOUNT_MARGIN_MODE_RETAIL_NETTING);
}

bool Mt5TradingAllowed()
{
   return TerminalIdentityValid()
      && AccountInfoInteger(ACCOUNT_MARGIN_MODE) == ACCOUNT_MARGIN_MODE_RETAIL_HEDGING
      && (bool)TerminalInfoInteger(TERMINAL_CONNECTED)
      && (bool)TerminalInfoInteger(TERMINAL_TRADE_ALLOWED)
      && (bool)MQLInfoInteger(MQL_TRADE_ALLOWED)
      && (bool)AccountInfoInteger(ACCOUNT_TRADE_ALLOWED)
      && (bool)AccountInfoInteger(ACCOUNT_TRADE_EXPERT);
}

bool Mt5AddSymbol(string &names[], const string name)
{
   if(name == "")
      return false;
   for(int index = 0; index < ArraySize(names); index++)
      if(names[index] == name)
         return true;
   if(ArraySize(names) >= 210)
      return false;
   int length = ArraySize(names);
   if(ArrayResize(names, length + 1) != length + 1)
      return false;
   names[length] = name;
   return true;
}

string Mt5SymbolJson(const string name)
{
   if(!SymbolSelect(name, true))
      return "";
   double minimum = 0, maximum = 0, step = 0, contract = 0;
   long digits = 0;
   if(!SymbolInfoDouble(name, SYMBOL_VOLUME_MIN, minimum)
      || !SymbolInfoDouble(name, SYMBOL_VOLUME_MAX, maximum)
      || !SymbolInfoDouble(name, SYMBOL_VOLUME_STEP, step)
      || !SymbolInfoDouble(name, SYMBOL_TRADE_CONTRACT_SIZE, contract)
      || !SymbolInfoInteger(name, SYMBOL_DIGITS, digits))
      return "";
   long minimumMicros = Mt5VolumeMicros(minimum);
   long maximumMicros = Mt5VolumeMicros(maximum);
   long stepMicros = Mt5VolumeMicros(step);
   if(minimumMicros < 1 || maximumMicros < minimumMicros || stepMicros < 1
      || !MathIsValidNumber(contract) || contract <= 0 || digits < 0 || digits > 10)
      return "";
   return "{\"name\":" + BridgeJsonString(name)
      + ",\"min_lot_micros\":" + IntegerToString(minimumMicros)
      + ",\"max_lot_micros\":" + IntegerToString(maximumMicros)
      + ",\"lot_step_micros\":" + IntegerToString(stepMicros)
      + ",\"contract_size\":" + BridgeJsonString(DoubleToString(contract, 8))
      + ",\"digits\":" + IntegerToString(digits)
      + ",\"base_currency\":" + BridgeAssetJson(SymbolInfoString(name, SYMBOL_CURRENCY_BASE))
      + ",\"quote_currency\":" + BridgeAssetJson(SymbolInfoString(name, SYMBOL_CURRENCY_PROFIT))
      + ",\"isin\":" + BridgeIsinJson(SymbolInfoString(name, SYMBOL_ISIN))
      + ",\"expiration_at\":" + BridgeExpirationJson(SymbolInfoInteger(name, SYMBOL_EXPIRATION_TIME))
      + ",\"economics\":" + DuplikatRiskSymbol(name) + "}";
}

bool Mt5HasPendingMarketExecution()
{
   int total = OrdersTotal();
   if(total < 0)
      return true;
   for(int index = 0; index < total; index++)
   {
      if(OrderGetTicket(index) == 0)
         return true;
      long type = OrderGetInteger(ORDER_TYPE);
      if(type == ORDER_TYPE_BUY || type == ORDER_TYPE_SELL)
         return true;
   }
   return OrdersTotal() != total;
}

string TerminalSnapshotBody(const string sessionId, const long sequence, const long observedAt)
{
   if(!TerminalIdentityValid() || !(bool)TerminalInfoInteger(TERMINAL_CONNECTED)
      || Mt5HasPendingMarketExecution())
      return "";
   int total = PositionsTotal();
   if(total < 0 || total > 200)
      return "";
   string names[];
   for(int index = 0; index < ArraySize(bridge_configured_symbols); index++)
      if(!Mt5AddSymbol(names, bridge_configured_symbols[index])) return "";
   ulong tickets[];
   long identifiers[];
   long volumes[];
   ArrayResize(tickets, total);
   ArrayResize(identifiers, total);
   ArrayResize(volumes, total);
   string positions = "";
   string eventPositions="";
   long serverOffset = ((long)TimeTradeServer() - (long)TimeGMT()) * 1000;
   for(int index = 0; index < total; index++)
   {
      ulong ticket = PositionGetTicket(index);
      string name = "", comment = "";
      long identifier = 0, openedAt = 0, type = 0, magic = 0, digits = 0;
      double volume = 0, stopLoss = 0, takeProfit = 0;
      if(ticket == 0
         || !PositionGetString(POSITION_SYMBOL, name)
         || !PositionGetString(POSITION_COMMENT, comment)
         || !PositionGetInteger(POSITION_IDENTIFIER, identifier)
         || !PositionGetInteger(POSITION_TIME_MSC, openedAt)
         || !PositionGetInteger(POSITION_TYPE, type)
         || !PositionGetInteger(POSITION_MAGIC, magic)
         || !PositionGetDouble(POSITION_VOLUME, volume)
         || !PositionGetDouble(POSITION_SL, stopLoss)
         || !PositionGetDouble(POSITION_TP, takeProfit)
         || !SymbolInfoInteger(name, SYMBOL_DIGITS, digits))
         return "";
      long micros = Mt5VolumeMicros(volume);
      if(identifier <= 0 || micros <= 0 || openedAt <= serverOffset
         || (type != POSITION_TYPE_BUY && type != POSITION_TYPE_SELL)
         || !MathIsValidNumber(stopLoss) || !MathIsValidNumber(takeProfit)
         || stopLoss < 0 || takeProfit < 0 || digits < 0 || digits > 10
         || !Mt5AddSymbol(names, name))
         return "";
      for(int previous = 0; previous < index; previous++)
         if(identifiers[previous] == identifier)
            return "";
      tickets[index] = ticket;
      identifiers[index] = identifier;
      volumes[index] = micros;
      eventPositions+=IntegerToString(identifier)+"|"+Mt5Unsigned(ticket)+"|"+name+"|"+(type==POSITION_TYPE_BUY ? "buy" : "sell")+"|"+
         IntegerToString(micros)+"|"+DoubleToString(stopLoss,(int)digits)+"|"+DoubleToString(takeProfit,(int)digits)+"\n";
      if(positions != "")
         positions += ",";
      positions += "{\"position_ref\":" + BridgeJsonString(IntegerToString(identifier))
         + ",\"ticket\":" + BridgeJsonString(Mt5Unsigned(ticket))
         + ",\"symbol\":" + BridgeJsonString(name)
         + ",\"side\":" + BridgeJsonString(type == POSITION_TYPE_BUY ? "buy" : "sell")
         + ",\"volume_micros\":" + IntegerToString(micros)
         + ",\"opened_at\":" + IntegerToString(openedAt - serverOffset)
         + ",\"stop_loss\":" + BridgeJsonString(DoubleToString(stopLoss, (int)digits))
         + ",\"take_profit\":" + BridgeJsonString(DoubleToString(takeProfit, (int)digits))
         + ",\"magic\":" + IntegerToString(magic)
         + ",\"comment\":" + BridgeJsonString(comment) + "}";
   }
   for(int index = 0; index < total; index++)
   {
      if(!PositionSelectByTicket(tickets[index])
         || PositionGetInteger(POSITION_IDENTIFIER) != identifiers[index]
         || Mt5VolumeMicros(PositionGetDouble(POSITION_VOLUME)) != volumes[index])
         return "";
   }
   if(PositionsTotal() != total || !TerminalIdentityValid()
      || !(bool)TerminalInfoInteger(TERMINAL_CONNECTED))
      return "";
   string symbols = "";
   for(int index = 0; index < ArraySize(names); index++)
   {
      string symbolJson = Mt5SymbolJson(names[index]);
      if(symbolJson == "")
         return "";
      if(symbols != "")
         symbols += ",";
      symbols += symbolJson;
   }
   if(!TerminalIdentityValid() || !(bool)TerminalInfoInteger(TERMINAL_CONNECTED))
      return "";
   string nettingProof=Mt5NettingSnapshot(observedAt);
   BridgeEventsObserve(eventPositions);
   return "{\"session_id\":" + BridgeJsonString(sessionId)
      + ",\"sequence\":" + IntegerToString(sequence)
      + ",\"observed_at\":" + IntegerToString(observedAt)
      + ",\"account\":{\"platform\":\"mt5\",\"login\":" + BridgeJsonString(IntegerToString(CapturedLogin))
      + ",\"server\":" + BridgeJsonString(CapturedServer)
      + ",\"demo\":"+(CapturedTradeMode==ACCOUNT_TRADE_MODE_DEMO ? "true" : "false")+",\"live_opt_in\":"+(AllowLiveTrading ? "true" : "false")+",\"hedged\":" + (AccountInfoInteger(ACCOUNT_MARGIN_MODE) == ACCOUNT_MARGIN_MODE_RETAIL_HEDGING ? "true" : "false")
      + ",\"connected\":true,\"trade_allowed\":" + (Mt5TradingAllowed() ? "true" : "false")
      + ",\"currency\":" + BridgeJsonString(AccountInfoString(ACCOUNT_CURRENCY))
      + ",\"economics\":" + DuplikatRiskAccount()
      + "},\"symbols\":[" + symbols + "],\"positions\":[" + positions
      + "],\"receipts\":" + BridgeReceiptJson() + ",\"netting_proof\":" + nettingProof + ",\"event_journal\":"+BridgeEventsJson()+",\"continuity_ok\":true}";
}

bool Mt5Quote(const string symbol, MqlTick &tick)
{
   if(!SymbolSelect(symbol, true) || !SymbolInfoTick(symbol, tick)
      || tick.bid <= 0 || tick.ask <= 0 || tick.ask < tick.bid)
      return false;
   long age = (long)TimeTradeServer() - (long)tick.time;
   return age >= -5 && age <= MathMax(1, MathMin(60, MaxQuoteAgeSeconds));
}

bool Mt5FillingMode(const string symbol, ENUM_ORDER_TYPE_FILLING &filling)
{
   long execution = 0, flags = 0;
   if(!SymbolInfoInteger(symbol, SYMBOL_TRADE_EXEMODE, execution)
      || !SymbolInfoInteger(symbol, SYMBOL_FILLING_MODE, flags))
      return false;
   if(execution == SYMBOL_TRADE_EXECUTION_INSTANT || execution == SYMBOL_TRADE_EXECUTION_REQUEST
      || (flags & SYMBOL_FILLING_FOK) == SYMBOL_FILLING_FOK)
   {
      filling = ORDER_FILLING_FOK;
      return true;
   }
   if((flags & SYMBOL_FILLING_IOC) == SYMBOL_FILLING_IOC)
   {
      filling = ORDER_FILLING_IOC;
      return true;
   }
   if(execution != SYMBOL_TRADE_EXECUTION_MARKET)
   {
      filling = ORDER_FILLING_RETURN;
      return true;
   }
   return false;
}

bool Mt5ValidPrice(const string symbol, const double price)
{
   if(!MathIsValidNumber(price) || price < 0)
      return false;
   if(price == 0)
      return true;
   double tickSize = 0, point = 0;
   long digits = 0;
   if(!SymbolInfoDouble(symbol, SYMBOL_TRADE_TICK_SIZE, tickSize)
      || !SymbolInfoDouble(symbol, SYMBOL_POINT, point)
      || !SymbolInfoInteger(symbol, SYMBOL_DIGITS, digits)
      || tickSize <= 0 || point <= 0 || digits < 0 || digits > 10)
      return false;
   double normalized = NormalizeDouble(MathRound(price / tickSize) * tickSize, (int)digits);
   return MathAbs(price - normalized) <= point * 0.1;
}

bool Mt5KnownRejection(const uint code)
{
   return code == 10004 || code == 10006 || code == 10007
      || (code >= 10013 && code <= 10022) || code == 10024 || code == 10025
      || code == 10026 || code == 10027 || code == 10029 || code == 10030
      || (code >= 10032 && code <= 10046);
}

bool Mt5SelectTarget(const BridgeCommand &command, ulong &ticket)
{
   long parsed = StringToInteger(command.ticket);
   if(parsed <= 0)
      return false;
   ticket = (ulong)parsed;
   if(!PositionSelectByTicket(ticket)
      || PositionGetString(POSITION_SYMBOL) != command.symbol
      || PositionGetInteger(POSITION_MAGIC) != command.magic)
      return false;
   long side = PositionGetInteger(POSITION_TYPE);
   return (command.side == "buy" && side == POSITION_TYPE_BUY)
      || (command.side == "sell" && side == POSITION_TYPE_SELL);
}

string Mt5OpenedPositionTicket(const BridgeCommand &command, const ulong deal)
{
   if(!TerminalIdentityValid())
      return "";
   long positionIdentifier = 0;
   if(deal > 0 && HistoryDealSelect(deal))
      positionIdentifier = HistoryDealGetInteger(deal, DEAL_POSITION_ID);
   string result = "";
   int matches = 0;
   int total = PositionsTotal();
   for(int index = 0; index < total; index++)
   {
      ulong ticket = PositionGetTicket(index);
      if(ticket == 0 || PositionGetString(POSITION_SYMBOL) != command.symbol
         || PositionGetInteger(POSITION_MAGIC) != command.magic)
         continue;
      if(positionIdentifier > 0 && PositionGetInteger(POSITION_IDENTIFIER) != positionIdentifier)
         continue;
      long side = PositionGetInteger(POSITION_TYPE);
      if((command.side == "buy" && side != POSITION_TYPE_BUY)
         || (command.side == "sell" && side != POSITION_TYPE_SELL))
         continue;
      result = Mt5Unsigned(ticket);
      matches++;
   }
   return matches == 1 && TerminalIdentityValid() ? result : "";
}

void TerminalExecute(const BridgeCommand &command, BridgeReceipt &receipt)
{
   if(command.netting)
   {
      Mt5ExecuteNetting(command,receipt);
      return;
   }
   receipt.command_id = command.id;
   receipt.status = "rejected";
   receipt.ticket = "";
   receipt.volume_micros = -1;
   receipt.error_code = "MT5_INVALID_COMMAND";
   if(!Mt5TradingAllowed())
   {
      receipt.error_code = "MT5_DEMO_OR_TRADING_GUARD";
      return;
   }
   long now = BridgeNowMillis();
   if(command.issued_at > now + 5000 || command.expires_at <= now
      || command.expires_at <= command.issued_at || command.expires_at - command.issued_at > 30000
      || command.magic <= 0 || (command.side != "buy" && command.side != "sell")
      || (command.kind != "open" && command.kind != "close" && command.kind != "amend"))
      return;
   if(!BridgeSupportedSymbol(command.symbol))
   {
      receipt.error_code = "MT5_SYMBOL_NOT_AVAILABLE";
      return;
   }
   if(command.kind == "open" && !BridgeConfiguredSymbol(command.symbol))
   {
      receipt.error_code = "MT5_SYMBOL_NOT_CONFIGURED";
      return;
   }
   if(!SymbolSelect(command.symbol, true))
   {
      receipt.error_code = "MT5_SYMBOL_NOT_AVAILABLE";
      return;
   }
   if(!Mt5ValidPrice(command.symbol, command.stop_loss) || !Mt5ValidPrice(command.symbol, command.take_profit))
   {
      receipt.error_code = "MT5_INVALID_PROTECTION_PRICE";
      return;
   }
   MqlTradeRequest request = {};
   MqlTradeResult result = {};
   MqlTradeCheckResult check = {};
   request.symbol = command.symbol;
   request.magic = (ulong)command.magic;
   request.deviation = (ulong)MathMax(0, MathMin(100, DeviationPoints));
   request.comment = "DK:" + StringSubstr(command.id, 0, 24);
   ulong targetTicket = 0;
   if(command.kind != "open" && !Mt5SelectTarget(command, targetTicket))
   {
      receipt.error_code = "MT5_TARGET_POSITION_MISMATCH";
      return;
   }
   if(command.kind == "amend")
   {
      MqlTick protectionTick = {};
      if(!Mt5Quote(command.symbol, protectionTick))
      {
         receipt.error_code = "MT5_STALE_OR_MISSING_QUOTE";
         return;
      }
      request.action = TRADE_ACTION_SLTP;
      request.position = targetTicket;
      request.sl = command.stop_loss;
      request.tp = command.take_profit;
   }
   else
   {
      if(command.volume_micros <= 0)
         return;
      double minimum = 0, maximum = 0, step = 0;
      if(!SymbolInfoDouble(command.symbol, SYMBOL_VOLUME_MIN, minimum)
         || !SymbolInfoDouble(command.symbol, SYMBOL_VOLUME_MAX, maximum)
         || !SymbolInfoDouble(command.symbol, SYMBOL_VOLUME_STEP, step))
         return;
      long minimumMicros = Mt5VolumeMicros(minimum), maximumMicros = Mt5VolumeMicros(maximum), stepMicros = Mt5VolumeMicros(step);
      if(minimumMicros <= 0 || maximumMicros < minimumMicros || stepMicros <= 0
         || command.volume_micros > maximumMicros)
         return;
      if(command.kind == "open")
      {
         if(command.volume_micros < minimumMicros
            || command.volume_micros % stepMicros != 0)
            return;
         int total = PositionsTotal();
         for(int index = 0; index < total; index++)
         {
            if(PositionGetTicket(index) == 0)
            {
               receipt.status = "unknown";
               receipt.error_code = "MT5_POSITION_READ_FAILED";
               return;
            }
            if(PositionGetInteger(POSITION_MAGIC) == command.magic)
            {
               receipt.status = "unknown";
               receipt.error_code = "MT5_MAGIC_ALREADY_PRESENT";
               return;
            }
         }
         long mode = SymbolInfoInteger(command.symbol, SYMBOL_TRADE_MODE);
         if(mode == SYMBOL_TRADE_MODE_DISABLED || mode == SYMBOL_TRADE_MODE_CLOSEONLY
            || (mode == SYMBOL_TRADE_MODE_LONGONLY && command.side == "sell")
            || (mode == SYMBOL_TRADE_MODE_SHORTONLY && command.side == "buy"))
            return;
         request.type = command.side == "buy" ? ORDER_TYPE_BUY : ORDER_TYPE_SELL;
         request.sl = command.stop_loss;
         request.tp = command.take_profit;
      }
      else
      {
         if(!Mt5SelectTarget(command, targetTicket))
            return;
         long currentMicros = Mt5VolumeMicros(PositionGetDouble(POSITION_VOLUME));
         long remainder = currentMicros - command.volume_micros;
         if(command.volume_micros > currentMicros || (remainder != 0 && remainder < minimumMicros)
            || (command.volume_micros < minimumMicros && remainder != 0)
            || (remainder != 0 && command.volume_micros % stepMicros != 0))
            return;
         request.position = targetTicket;
         request.type = command.side == "buy" ? ORDER_TYPE_SELL : ORDER_TYPE_BUY;
      }
      request.action = TRADE_ACTION_DEAL;
      request.volume = (double)command.volume_micros / 1000000.0;
      if(!Mt5FillingMode(command.symbol, request.type_filling))
      {
         receipt.error_code = "MT5_UNSUPPORTED_FILLING_MODE";
         return;
      }
      MqlTick tick = {};
      if(!Mt5Quote(command.symbol, tick))
      {
         receipt.error_code = "MT5_STALE_OR_MISSING_QUOTE";
         return;
      }
      long execution = SymbolInfoInteger(command.symbol, SYMBOL_TRADE_EXEMODE);
      request.price = execution == SYMBOL_TRADE_EXECUTION_MARKET ? 0 : (request.type == ORDER_TYPE_BUY ? tick.ask : tick.bid);
   }
   ResetLastError();
   if(!OrderCheck(request, check))
   {
      receipt.error_code = "MT5_CHECK_" + IntegerToString(check.retcode);
      return;
   }
   if(!Mt5TradingAllowed() || BridgeNowMillis() >= command.expires_at
      || (command.kind != "open" && !Mt5SelectTarget(command, targetTicket)))
   {
      receipt.error_code = "MT5_PRE_SEND_GUARD";
      return;
   }
   ResetLastError();
   bool sent = OrderSend(request, result);
   if(!TerminalIdentityValid())
   {
      receipt.status = "unknown";
      receipt.error_code = "MT5_IDENTITY_CHANGED_DURING_EXECUTION";
      return;
   }
   if(sent && (result.retcode == TRADE_RETCODE_DONE
      || (command.kind == "amend" && result.retcode == TRADE_RETCODE_NO_CHANGES)))
   {
      receipt.status = "filled";
      receipt.error_code = "";
      receipt.ticket = command.kind == "open" ? Mt5OpenedPositionTicket(command, result.deal) : command.ticket;
      receipt.volume_micros = command.kind == "amend" ? -1 : command.volume_micros;
      return;
   }
   receipt.status = result.volume > 0 || !Mt5KnownRejection(result.retcode) ? "unknown" : "rejected";
   receipt.error_code = "MT5_SEND_" + IntegerToString(result.retcode);
   receipt.ticket = command.kind == "open" ? Mt5OpenedPositionTicket(command, result.deal) : command.ticket;
   receipt.volume_micros = result.volume > 0 ? Mt5VolumeMicros(result.volume) : -1;
}

int OnInit()
{
   if(DeviationPoints < 0 || DeviationPoints > 100 || MaxQuoteAgeSeconds < 1 || MaxQuoteAgeSeconds > 60)
   {
      Print("Duplikat MT5: deviation must be between 0 and 100 points and maximum quote age between 1 and 60 seconds.");
      return INIT_PARAMETERS_INCORRECT;
   }
   CapturedLogin = AccountInfoInteger(ACCOUNT_LOGIN);
   CapturedTradeMode=AccountInfoInteger(ACCOUNT_TRADE_MODE);
   CapturedServer = AccountInfoString(ACCOUNT_SERVER);
   if(!TerminalIdentityValid() || CapturedServer == "")
   {
      Print("Duplikat MT5 requires a logged-in demo account. Netting accounts are supported as masters only.");
      return INIT_FAILED;
   }
   if(!BridgeConfigureSymbols(DuplikatSymbols))
   {
      Print("Duplikat MT5: DuplikatSymbols must list 1 to 10 distinct available broker symbols (ASCII letters, digits, _, ., # or -; maximum 40 characters each).");
      return INIT_PARAMETERS_INCORRECT;
   }
    string scope="mt5-"+IntegerToString(CapturedLogin)+"-"+CapturedServer+(CapturedTradeMode==ACCOUNT_TRADE_MODE_REAL ? "-live" : "");
    if(!BridgeInitialize(DuplikatUrl, AgentToken, AllowLocalHttp,scope))
      return INIT_FAILED;
    if(!BridgeEventsInitialize(scope)) { BridgeShutdown(); Print("Duplikat: event journal cannot be opened safely."); return INIT_FAILED; }
   if(UseLocalRelay && !BridgeEnableLocalRelay(LocalRelayUrl,false))
      return INIT_FAILED;
   if(UseLocalRelay ? !EventSetMillisecondTimer(50) : !EventSetTimer(2))
   {
      BridgeShutdown();
      return INIT_FAILED;
   }
   return INIT_SUCCEEDED;
}

void OnTimer()
{
   Mt5CaptureHistoryEvents();
   BridgePoll();
}

void OnTradeTransaction(const MqlTradeTransaction &transaction,const MqlTradeRequest &request,const MqlTradeResult &result)
{
   if((transaction.type==TRADE_TRANSACTION_DEAL_ADD || transaction.type==TRADE_TRANSACTION_DEAL_UPDATE) &&
      (!HistoryDealSelect(transaction.deal) || !Mt5CaptureDealEvent(transaction.deal))) BridgeEventsGap();
   BridgeMarkDirty();
}

void OnDeinit(const int reason)
{
   EventKillTimer();
   BridgeShutdown();
}

bool Mt5CaptureDealEvent(const ulong ticket)
{
   if(!TerminalIdentityValid() || ticket==0) return false;
   long type=0,entry=0,position=0,time=0;
   double volume=0,stopLoss=0,takeProfit=0;
   string symbol="";
   if(!HistoryDealGetInteger(ticket,DEAL_TYPE,type)) return false;
   if(type!=DEAL_TYPE_BUY && type!=DEAL_TYPE_SELL) return true;
   if(!HistoryDealGetInteger(ticket,DEAL_POSITION_ID,position) || !HistoryDealGetInteger(ticket,DEAL_ENTRY,entry) ||
      !HistoryDealGetInteger(ticket,DEAL_TIME_MSC,time) || !HistoryDealGetDouble(ticket,DEAL_VOLUME,volume) ||
      !HistoryDealGetString(ticket,DEAL_SYMBOL,symbol) || position<1 || time<1) return false;
   HistoryDealGetDouble(ticket,DEAL_SL,stopLoss); HistoryDealGetDouble(ticket,DEAL_TP,takeProfit);
   return BridgeEventsRecord("deal",IntegerToString(position),Mt5Unsigned(ticket),symbol,type==DEAL_TYPE_BUY ? "buy" : "sell",Mt5VolumeMicros(volume),
      DoubleToString(stopLoss,10),DoubleToString(takeProfit,10),"mt5-deal:"+Mt5Unsigned(ticket)+":"+IntegerToString(entry)+":"+IntegerToString(time));
}

long mt5_event_history_from=0,mt5_event_history_to=0;
int mt5_event_history_index=0,mt5_event_history_total=0;
ulong mt5_event_history_last=0;

void Mt5CaptureHistoryEvents()
{
   ulong micros=GetMicrosecondCount();
   if(!TerminalIdentityValid() || (mt5_event_history_last>0 && micros-mt5_event_history_last<1000000)) return;
   mt5_event_history_last=micros;
   if(mt5_event_history_to==0)
   {
      mt5_event_history_from=bridge_events_broker_cursor>0 ? bridge_events_broker_cursor-5000 : ((long)TimeTradeServer()-5)*1000;
      mt5_event_history_to=(long)TimeTradeServer()*1000;
      mt5_event_history_index=0;
   }
   if(!HistorySelect((datetime)(mt5_event_history_from/1000),(datetime)(mt5_event_history_to/1000))) { BridgeEventsGap(); return; }
   int total=HistoryDealsTotal();
   if(total>2000)
   {
      BridgeEventsGap();
      long middle=mt5_event_history_from+((mt5_event_history_to-mt5_event_history_from)/2000)*1000;
      if(middle>mt5_event_history_from && middle<mt5_event_history_to) { mt5_event_history_to=middle; mt5_event_history_index=0; }
      return;
   }
   if(mt5_event_history_index>0 && total!=mt5_event_history_total) mt5_event_history_index=0;
   mt5_event_history_total=total;
   int end=MathMin(total,mt5_event_history_index+32);
   for(int index=mt5_event_history_index;index<end;index++)
      if(!Mt5CaptureDealEvent(HistoryDealGetTicket(index))) { BridgeEventsGap(); return; }
   mt5_event_history_index=end;
   if(mt5_event_history_index>=total)
   {
      BridgeEventsCheckpoint(mt5_event_history_to);
      mt5_event_history_to=0;
   }
}
